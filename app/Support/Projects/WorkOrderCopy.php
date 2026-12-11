<?php

namespace App\Support\Projects;

use App\Models\Attachment;
use App\Models\Project;
use App\Support\Queue\CallingHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** A numbered edition of the crew-facing document, independent of scope acceptance and delivery. */
final readonly class WorkOrderCopy
{
    private function __construct(
        public WorkOrder $order,
        public ?WorkOrderWalkthrough $walkthrough,
        public int $number,
        public CarbonImmutable $issuedAt,
    ) {}

    public static function current(int $projectId, int $packageId): ?self
    {
        return DB::transaction(function () use ($projectId, $packageId): ?self {
            $project = Project::query()->lockForUpdate()->with(['location', 'property', 'handoff', 'colorSpecifications.lines'])->findOrFail($projectId);
            $package = $project->workPackages()->whereKey($packageId)->lockForUpdate()->withCount('revisions')
                ->with(['photos', 'currentAward.subcontractor.locations', 'currentAward.subcontractor.complianceRecords'])->firstOrFail();
            $order = WorkOrder::for($project, $package);
            if ($order === null) {
                return null;
            }

            $walkthrough = WorkOrderWalkthrough::fromHandoff($project->handoff);
            $subcontractor = $order->award->subcontractor;
            $timezone = CallingHours::timezoneFor($project->location);
            // Approved color versions and attachment contents are immutable.
            $hash = hash('sha256', json_encode([
                $project->title, $project->property->address, $project->handoff?->access, $order->handoffExclusions(),
                $package->name, $package->scope, $package->revisions_count, $package->working_days, $package->minimum_crew,
                $order->firstDay->toDateString(), $order->lastDay->toDateString(), $order->arrivalHash(), $timezone,
                $subcontractor->business_name, $subcontractor->contact_name, $subcontractor->phoneForDisplay(),
                $order->payoutCents, $order->deductionCents, $order->hasDeduction() ? $order->rate?->basis_points : null,
                $order->colors?->id, $order->missing(), $walkthrough?->url,
                $package->photos->whereIn('kind', array_keys($package->photoKinds()))
                    ->map(fn (Attachment $photo): array => [$photo->id, $photo->kind, $photo->original_name])->values()->all(),
            ], JSON_THROW_ON_ERROR));

            $number = $package->crew_copy_number;
            $issuedAt = $package->crew_copy_issued_at?->toImmutable();
            if ($issuedAt === null || $hash !== $package->crew_copy_hash) {
                $number++;
                $issuedAt = CarbonImmutable::now('UTC');
                DB::table('work_packages')->where('id', $package->id)->update([
                    'crew_copy_hash' => $hash, 'crew_copy_number' => $number, 'crew_copy_issued_at' => $issuedAt,
                ]);
            }

            return new self($order, $walkthrough, $number, $issuedAt->timezone($timezone));
        }, 3);
    }

    public function label(): string
    {
        return __('Crew copy :number', ['number' => $this->number]);
    }
}
