<?php

namespace App\Support\Attention;

use App\Enums\Permission;
use App\Models\AttentionItem;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Notifications\AppointmentBooked;
use App\Notifications\AppointmentChanged;
use App\Notifications\AttentionNotice;
use App\Notifications\EstimateShared;
use App\Notifications\ProjectNotice;
use App\Support\Projects\JobJourneyStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * A saved notice belongs to its recipient, but access to its record can end.
 * Resolve one page of notices together and leave the stored history intact.
 */
final class BellNotices
{
    /**
     * @param  Collection<int, DatabaseNotification>  $notices
     * @return array<string, array{message: string, url: string}>
     */
    public static function for(User $user, Collection $notices): array
    {
        $projectIds = $notices->where('type', ProjectNotice::class)->pluck('data.project_id')->filter();
        $projects = $projectIds->isEmpty() ? collect() : Project::query()->whereKey($projectIds->all())
            ->visibleOnJourneyTo($user)->with(['account', 'location'])->withExists('handoff')->get()->keyBy('id');

        $appointments = $notices->whereIn('type', [AppointmentBooked::class, AppointmentChanged::class]);
        $leadIds = $appointments->mapWithKeys(fn (DatabaseNotification $notice): array => [$notice->id => self::leadId($notice)]);
        $leads = $leadIds->isEmpty() ? collect() : Lead::query()->visibleTo($user)->whereKey($leadIds->all())->pluck('id')->flip();
        $items = self::attentionItems($user, $notices->where('type', AttentionNotice::class));
        $estimateIds = $notices->where('type', EstimateShared::class)->pluck('data.estimate_id')->filter();
        $estimates = $estimateIds->isEmpty() ? collect() : Estimate::query()->whereKey($estimateIds->all())
            ->whereNull('archived_at')->whereIn('lead_id', Lead::query()->visibleTo($user)->select('id'))
            ->get()->keyBy('id');

        $rows = [];
        foreach ($notices as $notice) {
            $data = $notice->data;
            $row = ['message' => __('This notice is no longer available.'), 'url' => route('dashboard')];
            if ($notice->type === ProjectNotice::class) {
                $job = $projects->get($data['project_id'] ?? null);
                if ($data['kind'] === ProjectNotice::READY_FOR_PRODUCTION) {
                    $row = self::handoff($user, $job);
                } elseif ($data['kind'] === ProjectNotice::DEPOSIT_PAID && $job !== null) {
                    $row = ['message' => $data['message'], 'url' => route('customers.journey', [
                        'account' => $job->account_id, 'project' => $job, 'stage' => 'production',
                    ]).'#project-step-welcome'];
                } elseif ($job !== null && ($data['kind'] !== ProjectNotice::HANDOFF_REMINDER || $user->can('completeHandoff', $job))) {
                    $url = match ($data['kind']) {
                        ProjectNotice::SCHEDULED, ProjectNotice::RESCHEDULED => route('customers.journey', [
                            'account' => $job->account_id, 'project' => $job, 'stage' => 'production',
                        ]).'#project-step-work',
                        ProjectNotice::ASSIGNED_TO_YOU, ProjectNotice::HAS_PRODUCTION_MANAGER => route('customers.journey', [
                            'account' => $job->account_id, 'project' => $job, 'stage' => 'production',
                        ]),
                        ProjectNotice::HANDOFF_CHANGED => route('customers.journey', [
                            'account' => $job->account_id, 'project' => $job, 'stage' => 'handoff',
                        ]),
                        ProjectNotice::WARRANTY_ASSIGNED, ProjectNotice::WARRANTY_UNOWNED => JobJourneyStep::panelUrl($job, 'warranty'),
                        ProjectNotice::AMBASSADOR_CUSTOM, ProjectNotice::AMBASSADOR_DUE => JobJourneyStep::panelUrl($job, 'ambassador'),
                        ProjectNotice::ACCURACY_STRIKES => JobJourneyStep::panelUrl($job, 'costing'),
                        default => $data['url'],
                    };
                    $row = ['message' => $data['message'], 'url' => $url];
                }
            } elseif ($notice->type === EstimateShared::class) {
                $estimate = $estimates->get($data['estimate_id']);
                if ($estimate !== null) {
                    $row = ['message' => $data['message'], 'url' => route('leads.estimate', [$estimate->lead_id, $estimate])];
                }
            } elseif ($notice->type === AttentionNotice::class) {
                $item = isset($data['attention_item_id'])
                    ? $items->get($data['attention_item_id'])
                    : $items->first(fn (AttentionItem $item): bool => $item->url === $data['url'] && __('Urgent: :title', ['title' => $item->title]) === $data['message']);
                if ($item !== null) {
                    $row = ['message' => $data['message'], 'url' => $item->url];
                }
            } elseif ($leadIds->has($notice->id) && $leads->has($leadIds->get($notice->id))) {
                $row = ['message' => $data['message'], 'url' => route('leads.show', $leadIds->get($notice->id))];
            }

            $rows[$notice->id] = $row;
        }

        return $rows;
    }

    /** Earlier appointment notices carried only the link to the Lead. */
    private static function leadId(DatabaseNotification $notice): int
    {
        if (isset($notice->data['lead_id'])) {
            return (int) $notice->data['lead_id'];
        }

        $url = $notice->data['url'] ?? '';
        $id = (int) basename($url);

        return $id > 0 && $url === route('leads.show', $id) ? $id : 0;
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $notices
     * @return Collection<int, AttentionItem>
     */
    private static function attentionItems(User $user, Collection $notices): Collection
    {
        if ($notices->isEmpty()) {
            return collect();
        }

        $ids = $notices->pluck('data.attention_item_id')->filter()->all();
        $legacy = $notices->whereNull('data.attention_item_id')->pluck('data.url')->all();
        $items = AttentionItem::query()->where('user_id', $user->id)
            ->where(fn (Builder $query) => $query->whereKey($ids)->orWhereIn('url', $legacy))->get();

        return Visibility::visibleTo($user, $items)->keyBy('id');
    }

    /** @return array{message: string, url: string} */
    private static function handoff(User $user, ?Project $job): array
    {
        if ($job === null || $job->awaiting_deposit || $job->isCancelled() || ! $job->handoff_exists
            || ! $user->hasPermissionAt(Permission::ProductionAccess, $job->location)) {
            return ['message' => __('This handoff is no longer available.'), 'url' => route('dashboard')];
        }

        $message = $job->production_manager_id === null
            ? __('Review handoff for :customer at :location.', ['customer' => $job->account->display_name, 'location' => $job->location->name])
            : __(':customer at :location has a Production Manager: :manager.', ['customer' => $job->account->display_name, 'location' => $job->location->name, 'manager' => $job->production_manager_name]);

        return ['message' => $message, 'url' => JobJourneyStep::reviewHandoffUrl($job)];
    }
}
