<?php

namespace App\Support\Projects;

use App\Enums\ColorReadiness;
use App\Models\ColorSpecification;
use App\Models\ComplianceRequirement;
use App\Models\InsuranceDeductionRate;
use App\Models\Project;
use App\Models\WorkOrderSent;
use App\Models\WorkPackage;
use App\Models\WorkPackageAward;
use App\Support\Subcontractors\Compliance;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a Work Package's work order says now (docs/slice-13-giving-work-plan.md,
 * step 13c; product-architecture.md, 6.6 and 7.2; decision 151, questions 7
 * to 9).
 *
 * The contents come from the package and the job. WorkOrderCopy numbers the
 * crew document separately from the record of each delivery.
 */
final readonly class WorkOrder
{
    private function __construct(
        public Project $project,
        public WorkPackage $package,
        public WorkPackageAward $award,
        public CarbonImmutable $firstDay,
        public CarbonImmutable $lastDay,
        public int $payoutCents,
        public ?InsuranceDeductionRate $rate,
        public int $deductionCents,
        public ?ColorSpecification $colors,
        public ?WorkOrderSent $lastSent,
    ) {}

    /**
     * The work order of a package given out, or nothing when nobody has the
     * work. The package should have its awards, schedules and sent records;
     * the Project its colors.
     *
     * @param  Collection<int, ComplianceRequirement>|null  $requirements
     * @param  (Closure(CarbonImmutable): ?InsuranceDeductionRate)|null  $rateOn
     */
    public static function for(Project $project, WorkPackage $package, ?Collection $requirements = null, ?Closure $rateOn = null): ?self
    {
        $award = $package->currentAward;

        if ($award === null) {
            return null;
        }

        [$first, $last] = $package->isScheduled()
            ? [CarbonImmutable::instance($package->scheduled_first_day), CarbonImmutable::instance($package->scheduled_last_day)]
            : [CarbonImmutable::instance($award->first_day), CarbonImmutable::instance($award->last_day)];

        $payout = (int) $package->payout_cents;
        $subcontractor = $award->subcontractor;
        $covered = collect(Compliance::for($subcontractor, $requirements)->items)->contains(fn (array $item): bool => $item['state'] === Compliance::COVERED);
        $rate = $covered ? ($rateOn ?? InsuranceDeductionRate::inForceOn(...))($first) : null;

        $colors = $project->color_readiness === ColorReadiness::Approved ? $project->colorSpecifications->first() : null;

        $lastSent = $package->relationLoaded('workOrdersSent') ? $package->workOrdersSent->first() : $package->workOrdersSent()->first();

        return new self($project, $package, $award, $first, $last, $payout, $rate, $rate?->of($payout) ?? 0, $colors, $lastSent);
    }

    /**
     * @param  Collection<int, WorkPackage>  $packages  In job order, with current awards and revision counts.
     * @param  Collection<int, ComplianceRequirement>|null  $requirements
     * @param  (Closure(CarbonImmutable): ?InsuranceDeductionRate)|null  $rateOn
     */
    public static function nextForCrew(Project $project, Collection $packages, bool $beforeStart, ?int $duePackageId = null, ?Collection $requirements = null, ?Closure $rateOn = null): ?self
    {
        $packages->filter(fn (WorkPackage $item): bool => $item->currentAward !== null && $item->hasStarted() && ! $item->hasFinished())
            ->loadMissing(['workOrdersSent' => fn ($sends) => $sends->limit(1)]);
        $candidates = $packages->filter(function (WorkPackage $package) use ($beforeStart, $duePackageId, $project): bool {
            if ($package->hasFinished() || $package->currentAward === null) {
                return false;
            }
            if ($package->revisions_count > 0) {
                return true;
            }
            if ($package->hasStarted()) {
                $lastSent = $package->workOrdersSent->first();

                return $lastSent !== null && $lastSent->arrival_hash !== self::packageArrivalHash($package);
            }

            return $beforeStart && ($duePackageId === null || $package->id === $duePackageId)
                && $package->isScheduled() && $project->color_readiness === ColorReadiness::Approved;
        })->sortByDesc(fn (WorkPackage $package): bool => $package->revisions_count > 0);
        if ($candidates->isEmpty()) {
            return null;
        }

        $candidates->loadMissing(['currentAward.subcontractor.locations', 'currentAward.subcontractor.complianceRecords',
            'workOrdersSent' => fn ($sends) => $sends->limit(1)]);
        $requirements ??= ComplianceRequirement::query()->active()->ordered()->get();
        foreach ($candidates as $package) {
            $order = self::for($project, $package, $requirements, $rateOn);
            if ($order !== null && ($package->revisions_count > 0 || $order->canBeSent())
                && ($order->lastSent === null || $order->changedSinceSent() || ! $order->award->matches($package))) {
                return $order;
            }
        }

        return null;
    }

    /**
     * Whether the subcontractor uses Banana's coverage, so a deduction applies.
     */
    public function hasDeduction(): bool
    {
        return $this->rate !== null && $this->deductionCents > 0;
    }

    /**
     * What the subcontractor is paid after the deduction.
     */
    public function payoutAfterDeduction(): int
    {
        return $this->payoutCents - $this->deductionCents;
    }

    /**
     * Older packages use the handoff. On a reviewed scope only a package
     * revision can change the instructions the crew accepted.
     */
    public function handoffExclusions(): ?string
    {
        if ($this->package->scope_reviewed) {
            return null;
        }

        $exclusions = trim((string) $this->project->handoff?->exclusions);

        return $exclusions === '' || mb_strtolower($exclusions) === 'none' ? null : $exclusions;
    }

    /**
     * What stops it being sent: the colors approved (decision 141), and the
     * subcontractor's acceptance of the current scope and payout.
     * The page and the refusal translate each reason.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $missing = [];

        if ($this->colors === null) {
            $missing[] = 'the customer\'s approval of the colors';
        }

        if (! $this->award->hasAcceptedScope($this->package)) {
            $missing[] = 'the subcontractor’s acceptance of the revised scope';
        }

        if ($this->award->payout_cents !== $this->payoutCents) {
            $missing[] = 'their acceptance of the payout it has now';
        }

        return $missing;
    }

    public function canBeSent(): bool
    {
        return $this->missing() === [];
    }

    public function arrivalHash(): ?string
    {
        return self::packageArrivalHash($this->package);
    }

    private static function packageArrivalHash(WorkPackage $package): ?string
    {
        $fields = [$package->arrival_from, $package->arrival_until, $package->arrival_contact_name, $package->arrival_contact_phone];

        return array_filter($fields) === [] ? null : hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }

    /**
     * Whether what it says has changed since it was last sent: another
     * subcontractor, another payout or deduction, other days, or another
     * scope (slice 18, step 18b).
     */
    public function changedSinceSent(): bool
    {
        $sent = $this->lastSent;

        return $sent !== null && (
            $sent->work_package_award_id !== $this->award->id
            || ($sent->scope !== null && $sent->scope !== $this->package->scope)
            || $sent->payout_cents !== $this->payoutCents
            || $sent->deduction_cents !== $this->deductionCents
            || $sent->arrival_hash !== $this->arrivalHash()
            || ! $sent->first_day->isSameDay($this->firstDay)
            || ! $sent->last_day->isSameDay($this->lastDay)
        );
    }
}
