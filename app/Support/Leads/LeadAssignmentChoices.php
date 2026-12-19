<?php

namespace App\Support\Leads;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

final class LeadAssignmentChoices
{
    /** @return Collection<int, User> */
    public static function eligibleAssignees(Lead $lead): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->with('accessGrants')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $user->canBeAssigned($lead))
            ->values();
    }

    /**
     * Restrict workload to actionable leads the person assigning can see,
     * even when an assignee also works at other locations.
     *
     * @param  Collection<int, User>  $assignees
     * @return array<int, int>
     */
    public static function openLeadCounts(User $viewer, Collection $assignees): array
    {
        return Lead::query()
            ->visibleTo($viewer)
            ->actionable()
            ->whereIn('assigned_user_id', $assignees->modelKeys())
            ->toBase()
            ->selectRaw('assigned_user_id, count(*) as open_leads')
            ->groupBy('assigned_user_id')
            ->pluck('open_leads', 'assigned_user_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }
}
