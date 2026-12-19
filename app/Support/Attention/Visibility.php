<?php

namespace App\Support\Attention;

use App\Enums\Permission;
use App\Models\AttentionItem;
use App\Models\Lead;
use App\Models\Location;
use App\Models\Subcontractor;
use App\Models\User;
use App\Support\Scorecards\ScorecardOwnership;
use Illuminate\Support\Collection;

/**
 * Who may see an item of Needs Attention (docs/slice-26-needs-attention-plan.md,
 * step 26b; decision 185, question 4): never one about a record the person
 * may not open. A role or location can change between sweeps.
 */
final class Visibility
{
    /**
     * Leads can move and a subcontractor may work at several locations.
     * Resolve those records together, including for the original recipient.
     *
     * @param  Collection<int, AttentionItem>  $items
     * @return Collection<int, AttentionItem>
     */
    public static function visibleTo(User $user, Collection $items): Collection
    {
        if ($items->isEmpty() || ! $user->isActive()) {
            return collect();
        }

        $locations = Location::query()->whereKey($items->pluck('location_id')->filter()->unique()->all())->get()->keyBy('id');
        $subjects = [];
        foreach ($items as $item) {
            [$kind, $id] = array_pad(explode(':', $item->subject_key, 3), 2, '');
            $subjects[$kind][] = (int) $id;
        }

        $leads = isset($subjects['lead'])
            ? Lead::query()->visibleTo($user)->whereKey($subjects['lead'])->pluck('id')->flip()
            : collect();
        $subcontractors = isset($subjects['subcontractor'])
            ? Subcontractor::query()->with('locations')->whereKey($subjects['subcontractor'])->get()->filter(fn (Subcontractor $subcontractor): bool => $user->can('view', $subcontractor))->keyBy('id')
            : collect();

        return $items->filter(function (AttentionItem $item) use ($user, $locations, $leads, $subcontractors): bool {
            $location = $locations->get($item->location_id);
            [$kind, $id] = array_pad(explode(':', $item->subject_key, 3), 2, '');

            return match ($kind) {
                'period' => $user->hasPermissionAcrossAllLocations(Permission::ManageCompensation),
                'quickbooks' => $user->hasPermissionAcrossAllLocations(Permission::ManageLocations),
                'scorecard' => $location !== null && ScorecardOwnership::canView($user, $location),
                'lead' => $leads->has((int) $id),
                'subcontractor' => $subcontractors->has((int) $id),
                'project', 'ambassador', 'adjustment', 'payment', 'warranty' => $location !== null
                    && $user->hasPermissionAt(Permission::ViewProjects, $location)
                    && ($item->rule !== 'below_target_margin' || $user->hasPermissionAt(Permission::ViewPayouts, $location)),
                default => false,
            };
        });
    }
}
