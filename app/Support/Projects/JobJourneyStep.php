<?php

namespace App\Support\Projects;

use App\Enums\ProjectProductionState;
use App\Models\Project;
use App\Models\ProjectAmbassadorObligation;
use App\Models\ProjectCompletionStep;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Models\PunchItem;
use App\Models\User;
use App\Models\WarrantyCase;
use App\Models\WorkPackage;
use App\Support\Queue\CallingHours;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Gate;

/**
 * @phpstan-type Step array{stage:string, action:string, owner:string, detail:string, url:?string, upcomingStart?:string, updatedToday?:bool, progressPackage?:array{id:int, name:string}}
 */
final readonly class JobJourneyStep
{
    private function __construct(private Project $job, private User $viewer) {}

    public static function crewStartLabel(CarbonInterface $start, CarbonInterface $today): string
    {
        return __('Crew starts :day', ['day' => $start->format($start->year === $today->year ? 'D, M j' : 'D, M j, Y')]);
    }

    /** @param array<string, string|int|null> $context */
    public static function reviewHandoffUrl(Project $project, array $context = []): string
    {
        if ($project->awaiting_deposit) {
            return route('projects.handoff-review', ['project' => $project, ...$context]);
        }

        return route('customers.journey', ['account' => $project->account_id, 'project' => $project->id, 'stage' => 'handoff', ...$context]).'#production-handoff-review';
    }

    /** @param array<string, string|int|null> $context */
    public static function paymentsUrl(Project $project, ProjectInvoice|ProjectPayment|null $target = null, array $context = []): string
    {
        $anchor = match (true) {
            $target instanceof ProjectPayment => 'payment-'.$target->id,
            $target instanceof ProjectInvoice => 'invoice-'.$target->id,
            default => 'project-step-payments',
        };

        return self::panelUrl($project, 'payments', $context, $anchor);
    }

    /** @param array<string, string|int|null> $context */
    public static function panelUrl(Project $project, string $panel, array $context = [], ?string $anchor = null): string
    {
        return route('customers.journey', [
            'account' => $project->account_id, 'project' => $project->id, 'panel' => $panel, ...$context,
        ]).'#'.($anchor ?? 'project-step-'.$panel);
    }

    /** @return Step */
    public static function for(Project $project, User $viewer): array
    {
        Gate::forUser($viewer)->authorize('viewOnJourney', [$project, $project->account_id]);

        return (new self($project, $viewer))->next();
    }

    /** @return Step */
    private function next(): array
    {
        $job = $this->job;
        $pm = $job->production_manager_name ?? __('Production Manager');

        if ($job->isCancelled()) {
            return $this->step('handoff', __('Sale cancelled'), __('Sales'), __('This job is kept for reference.'), null);
        }

        if ($job->production_state === ProjectProductionState::SignedOff) {
            return $this->afterSignoff();
        }

        if ($job->production_state === ProjectProductionState::WorkComplete && $job->production_manager_id !== null) {
            return $this->completion($pm);
        }

        $new = $job->production_state === ProjectProductionState::NewFromSales;
        if ($new && ! $job->hasHandoff() && (! $job->awaiting_deposit || $this->viewer->can('completeHandoff', $job) || ! $this->viewer->can('recordPayments', $job))) {
            return $this->step('handoff', __('Complete the sales handoff'), $job->salesperson_name ?? __('Sales'), $job->awaiting_deposit ? __('Sales can hand over what was promised while the deposit is outstanding.') : __('Confirm the scope and promises Production will receive.'), $this->journey('handoff', 'journey-handoff', 'completeHandoff'));
        }

        if ($new && $job->awaiting_deposit) {
            return $this->deposit();
        }

        if ($job->production_manager_id === null) {
            $canTake = $this->viewer->can('take', $job);

            $assignment = $this->journey('production', 'project-step-owner', 'assignProductionManager');
            $action = match (true) {
                $canTake => __('Review handoff'),
                $assignment !== null => __('Assign a Production Manager'),
                default => __('Waiting for Production to take the job'),
            };

            return $this->step('production', $action, __('Production at :location', ['location' => $job->location->name]), __('The handoff is ready. A Production Manager can take the job, or a location manager can assign it.'), $canTake ? self::reviewHandoffUrl($job) : $assignment);
        }

        $preparing = $new || $job->production_state === ProjectProductionState::PreProduction;
        if ($preparing && $job->welcome_call_on === null) {
            $due = RoughTimeframe::welcomeCallDueAt($job)?->timezone(CallingHours::timezoneFor($job->location));
            $detail = $due === null ? __('Introduce yourself and review the promises made at the sale.') : __('Welcome call due :when.', ['when' => $due->format('M j, g:i A T')]);

            return $this->step('production', __('Prepare welcome call'), $pm, $detail, $this->journey('production', 'project-step-welcome', 'managePreProduction'));
        }

        if ($preparing && RoughTimeframe::of($job) === null) {
            return $this->step('production', __('Set the rough timeframe'), $pm, __('Record the earliest and latest expected start before booking dates.'), $this->journey('production', 'project-step-timeframe', 'managePreProduction'));
        }

        $packages = $job->workPackages()->withCount('revisions')->with(['currentAward', 'windows', 'latestDailyUpdate'])->get();
        $today = RoughTimeframe::today($job->location);
        $unfinished = $packages->reject(fn (WorkPackage $item): bool => $item->hasFinished());
        $scheduledCrews = $unfinished->filter(fn (WorkPackage $item): bool => ! $item->hasStarted() && $item->isScheduled() && $item->currentAward !== null)
            ->sortBy('scheduled_first_day');
        $dueStart = $scheduledCrews->first(fn (WorkPackage $item): bool => $item->scheduled_first_day?->lessThanOrEqualTo($today) === true);
        $underway = $unfinished->filter(fn (WorkPackage $item): bool => $item->hasStarted() && $item->currentAward !== null);
        $package = $dueStart ?? $underway->first(fn (WorkPackage $item): bool => ! $item->latestDailyUpdate?->work_day->isSameDay($today))
            ?? $unfinished->first(fn (WorkPackage $item): bool => ! $item->isScheduled() || $item->currentAward === null)
            ?? $underway->first()
            ?? $scheduledCrews->first();

        if ($package === null) {
            return $this->step('production', WorkFromEstimate::reviewLabel($job), $pm, __('Review the scope and confirm the crew instructions, working days and crew size.'), $this->journey('production', 'project-step-work', 'managePreProduction', ['review_scope' => $job->id]));
        }

        if ($this->viewer->can('managePayouts', $job)) {
            $beforeStart = ! $package->hasStarted() && $package->isScheduled() && $package->currentAward !== null;
            $order = WorkOrder::nextForCrew($job, $packages, $beforeStart, $dueStart?->id);
            if ($order !== null) {
                if (! $order->award->matches($order->package)) {
                    $action = $order->award->hasAcceptedScope($order->package) ? __('Get crew acceptance for revised payout') : __('Get crew acceptance for revised scope');

                    return $this->step('production', $action, $pm,
                        __('Review the changes to :package with the crew and record who accepted them.', ['package' => $order->package->name]),
                        $this->journey('production', 'crew-acceptance-'.$order->package->id, 'managePayouts'));
                }

                if ($order->colors === null) {
                    return $this->step('production', __('Review colors for revised work order'), $pm,
                        __('The crew accepted :package. Record the homeowner’s color approval before sending the order.', ['package' => $order->package->name]),
                        $this->journey('production', 'project-step-colors', 'managePayouts', ['work_order' => $order->package->id]));
                }

                return $this->step('production', $order->lastSent !== null || $order->package->revisions_count > 0 ? __('Send revised work order') : __('Review and send crew work order'), $pm,
                    __('Send the work order for :package to the crew, then record how and when you sent it.', ['package' => $order->package->name]),
                    route('projects.work-order', ['project' => $job, 'workPackage' => $order->package, 'via' => 'journey']));
            }
        }

        $start = $package->scheduled_first_day;
        if (! $package->hasStarted() && $package->currentAward !== null && $package->isScheduled() && $start !== null) {
            if ($start->greaterThan($today)) {
                return [...$this->step('production', self::crewStartLabel($start, $today), $pm,
                    __('The homeowner confirmed this start date for :package. Confirm the actual start once work begins.', ['package' => $package->name]),
                    $this->journey('production', 'work-schedule-'.$package->id, 'managePreProduction')), 'upcomingStart' => $start->toDateString()];
            }

            return $this->step('production', __('Confirm crew started'), $pm,
                __('The crew was scheduled for :day. Confirm with the crew, then record the day work actually began on :package.', ['day' => $start->format('D, M j, Y'), 'package' => $package->name]),
                $this->journey('production', 'crew-start-'.$package->id, 'managePreProduction'));
        }

        if ($package->hasStarted() && $package->currentAward !== null) {
            $update = $package->latestDailyUpdate;
            $anchor = 'work-progress-'.$package->id;
            if ($update !== null && $update->work_day->isSameDay($today)) {
                return [...$this->step('production', __('View daily update'), $pm,
                    __('Updated today by :name · :package', ['name' => $update->recorded_by_name, 'package' => $package->name]),
                    $this->journey('production', $anchor, 'managePreProduction')), 'updatedToday' => true];
            }

            return [...$this->step('production', __('Log daily update'), $pm,
                __('Record what the crew got done on :package and anything holding up work.', ['package' => $package->name]),
                $this->journey('production', $anchor, 'managePreProduction', ['daily_update' => $package->id])), 'progressPackage' => ['id' => $package->id, 'name' => $package->name]];
        }

        [$action, $ability] = match (true) {
            ! $package->isScheduled() && $package->windows->where('first_day', '>=', $today)->isEmpty() => [__('Record dates offered to the homeowner'), 'managePreProduction'],
            $package->currentAward === null && $package->payout_cents === null => [__('Set crew payout'), 'managePayouts'],
            $package->currentAward === null => [__('Arrange the crew'), 'managePayouts'],
            default => [__('Record the homeowner’s confirmed dates'), 'managePreProduction'],
        };

        return $this->step('production', $action, $pm, __('Work package: :name.', ['name' => $package->name]), $this->journey('production', 'work-package-'.$package->id, $ability));
    }

    /** @return Step */
    private function deposit(): array
    {
        $job = $this->job;
        $owner = __('Finance at :location', ['location' => $job->location->name]);
        $payments = Payments::for($job);
        $pending = $payments->depositPaymentsAwaitingApproval();
        $canRecord = $this->viewer->can('recordPayments', $job);
        $canApprove = $this->viewer->can('approvePayments', $job);
        $url = $canRecord ? self::paymentsUrl($job, $payments->deposit()) : null;
        if ($pending->isEmpty()) {
            return $this->step('handoff', $canRecord ? __('Review the deposit') : __('Waiting for the deposit'), $owner,
                $canRecord ? $payments->depositHoldLabel() : __('Production can take this job when its deposit is collected or waived.'), $url);
        }

        $mismatch = $pending->first(fn (ProjectPayment $payment): bool => $payment->hasMismatch());
        if ($mismatch !== null) {
            return $this->step('handoff', $canApprove ? PaymentExceptions::action($mismatch) : __('Waiting for Finance'), $owner,
                $payments->depositHoldDetail(), $canApprove ? self::paymentsUrl($job, $mismatch) : null);
        }

        $ready = $pending->filter(fn (ProjectPayment $payment): bool => $payment->isReadyForApproval());
        $excess = $ready->first(fn (ProjectPayment $payment): bool => $payments->exceedsInvoiceBalance($payment));
        if ($excess !== null) {
            return $this->step('handoff', $canApprove ? __('Check the invoice balance') : __('Waiting for Finance'), $owner,
                $payments->depositHoldDetail(), $canApprove ? self::paymentsUrl($job, $excess) : null);
        }

        $approval = $canApprove ? $ready->first(fn (ProjectPayment $payment): bool => ! $payment->requiresOtherApprover($this->viewer)) : null;
        if ($approval !== null) {
            $detail = match ($approval->method) {
                'ach' => __('Verify that the bank accepted this transfer before approving it.'),
                'card' => __('Verify the card capture before approving it.'),
                'financing' => __('Verify that the lender disbursed these funds before approving them.'),
                'cash', 'check' => __('Verify the payment against the bank before approving it.'),
                default => __('Verify the payment evidence before approving it.'),
            };

            return $this->step('handoff', __('Review the deposit payment'), $owner, $detail, self::paymentsUrl($job, $approval));
        }

        if ($ready->isNotEmpty()) {
            return $this->step('handoff', __('Waiting for deposit approval'), $owner,
                $canApprove ? __('You recorded this payment. Another Finance approver or the Owner must verify it.') : $payments->depositHoldDetail(), null);
        }

        return $this->step('handoff', $canRecord ? __('Waiting for Square') : __('Waiting for payment confirmation'), $owner, $payments->depositHoldDetail(), null);
    }

    /** @return Step */
    private function completion(string $pm): array
    {
        $steps = ProjectCompletionStep::query()->where('project_id', $this->job->id)->pluck('kind');
        if ($steps->contains(ProjectCompletionStep::KIND_INSPECTION) && $steps->contains(ProjectCompletionStep::KIND_WALKTHROUGH)) {
            $repair = PunchItem::query()->where('project_id', $this->job->id)->whereNull('done_on')->orderBy('id')->first(['id']);
            if ($repair !== null) {
                return $this->step('completion', __('Finish the open punch list'), $pm,
                    __('Verify each remaining repair before customer signoff.'),
                    $this->journey('completion', 'punch-item-'.$repair->id, 'managePreProduction'));
            }
        }

        [$action, $anchor] = match (true) {
            ! $steps->contains(ProjectCompletionStep::KIND_INSPECTION) => [__('Record the internal inspection'), 'completion-inspection'],
            ! $steps->contains(ProjectCompletionStep::KIND_WALKTHROUGH) => [__('Walk through the job with the homeowner'), 'completion-walkthrough'],
            default => [__('Record customer signoff'), 'completion-signoff'],
        };

        return $this->step('completion', $action, $pm, __('The crew has finished its work. Record the homeowner’s acceptance after the walkthrough and punch list.'), $this->journey('completion', $anchor, 'managePreProduction'));
    }

    /** @return Step */
    private function afterSignoff(): array
    {
        $job = $this->job;
        $payments = Payments::for($job);
        $handoff = self::financeHandoff($job, $payments->final() !== null);
        if ($handoff !== null) {
            return $handoff;
        }
        $paymentUrl = $this->viewer->can('recordPayments', $job) ? self::paymentsUrl($job, $payments->final()) : null;
        $costing = self::costingStep($job, $this->viewer, $payments);

        if ($costing !== null && $costing['url'] !== null && ($job->production_manager_id === $this->viewer->id || $payments->final() !== null)) {
            return $costing;
        }

        if ($payments->final() === null) {
            return $this->step('completion', __('Review final billing'), __('Finance at :location', ['location' => $job->location->name]), __('The job is signed off. Check the final invoice and any outstanding change orders.'), $paymentUrl);
        }

        if ($payments->hasOpenBalance()) {
            $due = $payments->balanceDueOn();

            $action = $payments->isToChaseToday() || $payments->inCollections() ? __('Follow up on the final balance') : __('Check final payment status');

            return $this->step('completion', $action, $payments->chasedBy(), $due === null ? __('The final invoice has a balance.') : __('Final balance due :day.', ['day' => $due->format('M j, Y')]), $paymentUrl);
        }

        if ($costing !== null) {
            return $costing;
        }

        $case = $job->warrantyCases()->whereIn('state', [WarrantyCase::OPEN, WarrantyCase::SCHEDULED])->oldest('id')->first();
        if ($case !== null) {
            return $this->step('completion', __('Review the open warranty case'), $case->owner_name ?? __('Location manager'), __('Track the reported concern separately from the completed job.'), route('projects.warranty-case', [$job, $case]));
        }

        return $this->step('completion', __('Financially closed'), __('Finance at :location', ['location' => $job->location->name]), __('The homeowner signed off, the balance is settled and Finance closed the job.'), null);
    }

    /** @return Step|null */
    public static function financeHandoff(Project $job, bool $hasFinalInvoice): ?array
    {
        if ($hasFinalInvoice || $job->isCancelled() || $job->production_state !== ProjectProductionState::SignedOff
            || ! in_array($job->latestCostingStep?->kind, [JobCosting::SUBMITTED, JobCosting::REOPENED], true)) {
            return null;
        }

        $url = route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'stage' => 'completion']);

        return self::step('completion', __('With Finance'), __('Finance at :location', ['location' => $job->location->name]),
            __('Review the final invoice and approve the final gross margin. Either can be done first.'), $url.'#project-step-finance');
    }

    /**
     * Production and Finance can work on costing while final billing is under way.
     * The URL is present only for someone who can do the displayed task.
     *
     * @return Step|null
     */
    public static function costingStep(Project $job, User $viewer, ?Payments $payments = null): ?array
    {
        $state = $job->latestCostingStep->kind ?? JobCosting::OPEN;
        if ($job->production_state !== ProjectProductionState::SignedOff || $state === JobCosting::CLOSED || $job->isCancelled()) {
            return null;
        }

        $pm = $job->production_manager_name ?? __('Production Manager');
        $finance = __('Finance at :location', ['location' => $job->location->name]);
        $costsUrl = self::panelUrl($job, 'costing');

        if ($state === JobCosting::OPEN) {
            $canManage = $viewer->can('manageCosts', $job);
            $missing = $job->relationLoaded('workPackages')
                ? $job->workPackages->first(fn (WorkPackage $package): bool => $package->payout_cents === null)
                : $job->workPackages()->whereNull('payout_cents')->first();
            if ($missing !== null) {
                return self::step('completion', __('Set crew payout'), $pm, __('Set the payout for :package before submitting job costs.', ['package' => $missing->name]), $canManage ? route('customers.journey', ['account' => $job->account_id, 'project' => $job, 'stage' => 'production']).'#work-package-'.$missing->id : null);
            }

            return self::step('completion', __('Enter job costs'), $pm, __('Check the crew payouts and direct costs, then submit them to Finance.'), $canManage ? $costsUrl : null);
        }

        $canReconcile = $viewer->can('reconcileCosts', $job) && $viewer->can('viewPayouts', $job);
        if ($state === JobCosting::SUBMITTED || $state === JobCosting::REOPENED) {
            return self::step('completion', __('Approve final gross margin'), $finance, __('Review the submitted costs and approve the final margin.'), $canReconcile ? $costsUrl : null);
        }

        if ($job->ambassadorObligations()->where('state', ProjectAmbassadorObligation::OPEN)->exists()) {
            return self::step('completion', __('Review Brand Ambassador obligations'), $pm, __('Record the outcome of each remaining obligation or defer it to a date before Finance closes the job.'), $viewer->can('handleAmbassador', $job) ? self::panelUrl($job, 'ambassador') : null);
        }

        if (($payments ?? Payments::for($job))->state() !== Payments::PAID_IN_FULL) {
            return null;
        }

        return self::step('completion', __('Close job financially'), $finance, __('The homeowner signed off, the invoice is settled and Finance approved the margin.'), $canReconcile ? $costsUrl : null);
    }

    /** @param array<string, int> $query */
    private function journey(string $stage, string $anchor, string $ability, array $query = []): ?string
    {
        return $this->viewer->can($ability, $this->job)
            ? route('customers.journey', ['account' => $this->job->account_id, 'project' => $this->job->id, 'stage' => $stage, ...$query]).'#'.$anchor
            : null;
    }

    /** @return Step */
    private static function step(string $stage, string $action, string $owner, string $detail, ?string $url): array
    {
        return compact('stage', 'action', 'owner', 'detail', 'url');
    }
}
