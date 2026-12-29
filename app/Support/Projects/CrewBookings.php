<?php

namespace App\Support\Projects;

use App\Models\Location;
use App\Models\Project;
use App\Models\WarrantyCase;
use App\Models\WorkPackage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/** Local commitments before any display filters. A shared date warrants a check, never a refusal. */
final class CrewBookings
{
    /** @var array<int, array<string, array{first: string, last: string}>> */
    private array $commitments = [];

    /**
     * The caller supplies the authorized job or schedule location. Confirmed dates
     * supersede the window originally accepted by the subcontractor.
     */
    public static function during(Location $location, string $first, string $last): self
    {
        $bookings = new self;
        $end = $last.' 23:59:59';
        $jobs = Project::query()->standing()->releasedToProduction()->where('location_id', $location->id)->select('id');

        $work = WorkPackage::query()
            ->whereIn('project_id', $jobs)
            ->whereNull('work_finished_on')
            ->whereHas('currentAward')
            ->where(function (Builder $dates) use ($first, $end): void {
                $dates->where(fn (Builder $confirmed) => $confirmed
                    ->where('scheduled_first_day', '<=', $end)->where('scheduled_last_day', '>=', $first))
                    ->orWhere(fn (Builder $pending) => $pending->whereNull('scheduled_first_day')
                        ->whereHas('currentAward', fn (Builder $award) => $award
                            ->where('first_day', '<=', $end)->where('last_day', '>=', $first)));
            })
            ->with('currentAward:id,work_package_id,subcontractor_id,first_day,last_day')
            ->get(['id', 'scheduled_first_day', 'scheduled_last_day']);

        foreach ($work as $package) {
            $award = $package->currentAward;
            if ($award !== null) {
                $bookings->commitments[$award->subcontractor_id]['package-'.$package->id] = [
                    'first' => max($first, ($package->scheduled_first_day ?? $award->first_day)->toDateString()),
                    'last' => min($last, ($package->scheduled_last_day ?? $award->last_day)->toDateString()),
                ];
            }
        }

        $visits = WarrantyCase::query()->whereIn('project_id', $jobs)
            ->where('state', WarrantyCase::SCHEDULED)->whereNotNull('subcontractor_id')
            ->whereBetween('visit_on', [$first, $end])
            ->get(['id', 'subcontractor_id', 'visit_on']);
        foreach ($visits as $visit) {
            if ($visit->subcontractor_id !== null && $visit->visit_on !== null) {
                $day = $visit->visit_on->toDateString();
                $bookings->commitments[$visit->subcontractor_id]['warranty-'.$visit->id] = ['first' => $day, 'last' => $day];
            }
        }

        return $bookings;
    }

    public function overlaps(?int $crew, string $except, CarbonInterface $first, CarbonInterface $last): bool
    {
        foreach ($this->commitments[$crew] ?? [] as $key => $booking) {
            if ($key !== $except && $booking['first'] <= $last->toDateString() && $booking['last'] >= $first->toDateString()) {
                return true;
            }
        }

        return false;
    }
}
