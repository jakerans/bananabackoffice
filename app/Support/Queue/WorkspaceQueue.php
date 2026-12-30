<?php

namespace App\Support\Queue;

use App\Enums\CallQueue;
use App\Enums\LeadStatus;
use App\Enums\WorkActivity;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/** A read-only preview. ClaimNextLead remains the only way to reserve a cadence. */
final class WorkspaceQueue
{
    public function __construct(private QueueEligibility $eligibility) {}

    /** @return array<string, int> */
    public function waiting(User $user): array
    {
        $time = now();
        $scope = $this->eligibility->scope($user, $time);
        $groups = DueQueue::candidateQuery($scope, $time)
            ->whereNotExists(DueQueue::runningCooldown($user->id, $time, 'c.id'))
            ->selectRaw('c.queue, c.cycle, c.attempts_made, count(*) as total')
            ->groupBy('c.queue', 'c.cycle', 'c.attempts_made')
            ->get();

        $waiting = [WorkActivity::Callback->value => $this->callbacks($user, $scope)->count()];
        foreach ($groups as $group) {
            $type = WorkActivity::forCadence(CallQueue::from($group->queue), (int) $group->cycle, (int) $group->attempts_made);
            $waiting[$type->value] = ($waiting[$type->value] ?? 0) + (int) $group->total;
        }

        return $waiting;
    }

    public function callback(User $user, ?int $id = null): ?Lead
    {
        return $this->callbacks($user, $this->eligibility->scope($user, now()))
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->with('location')
            ->orderBy('follow_up_on')
            ->orderBy('id')
            ->first();
    }

    /**
     * @param  array{locations: list<int>, unrouted: bool, anywhere: bool}  $scope
     * @return Builder<Lead>
     */
    private function callbacks(User $user, array $scope): Builder
    {
        return Lead::query()->visibleTo($user)
            ->where('assigned_user_id', $user->id)
            ->where('status', LeadStatus::Nurture)
            ->whereDate('follow_up_on', '<=', Lead::today())
            ->where(function (Builder $query) use ($scope): void {
                $query->whereIn('location_id', $scope['locations']);
                if ($scope['unrouted']) {
                    $query->orWhereNull('location_id');
                }
            });
    }
}
