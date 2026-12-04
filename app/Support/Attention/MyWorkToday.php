<?php

namespace App\Support\Attention;

use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Access\LocationContext;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Projects\JobJourneyStep;
use App\Support\Proposals\ProposalValidity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\LazyCollection;

/**
 * A short preview of the next items a person can act on in their working location.
 *
 * @phpstan-type Task array{customer: string, action: string, detail: string, url: string, callbacks?: list<array{label: string, url: string}>, otherVisits?: list<array{action: string, detail: string, url: string}>}
 */
final readonly class MyWorkToday
{
    private const int PER_LIST = 2;

    public function __construct(private User $viewer, private LocationContext $context) {}

    /** @return list<Task> */
    public function tasks(): array
    {
        $tasks = [];
        if ($this->viewer->hasPermissionIn(Permission::SalesAccess, $this->context)) {
            $tasks = $this->salesTasks();
        }
        if ($this->viewer->hasPermissionIn(Permission::ProductionAccess, $this->context)) {
            $tasks = [...$tasks, ...$this->jobs(), ...$this->unclaimedHandoffs()];
        }
        if ($this->viewer->hasPermissionIn(Permission::FinanceAccess, $this->context)) {
            $tasks = [...$tasks, ...$this->billing()];
        }

        return $tasks;
    }

    /** @return list<int> */
    private function locations(Permission $permission): array
    {
        return $this->context->location !== null
            ? [$this->context->location->id]
            : array_values($this->viewer->locationsWhere($permission)->map(fn (Location $location): int => $location->id)->all());
    }

    /** @return list<Task> */
    private function salesTasks(): array
    {
        $visits = Appointment::query()->standing()->where('salesperson_id', $this->viewer->id)
            ->whereIn('location_id', $this->locations(Permission::SalesAccess))
            ->where('ends_at', '>=', now())->where('starts_at', '<', now()->addDay())
            ->whereHas('lead', fn (Builder $lead) => $lead->visibleTo($this->viewer)
                ->where('assigned_user_id', $this->viewer->id)
                ->whereColumn('leads.account_id', 'appointments.account_id')->whereColumn('leads.location_id', 'appointments.location_id'))
            ->with(['lead', 'account', 'location'])->orderBy('starts_at')->orderBy('id')->lazy(10)
            ->filter(fn (Appointment $visit): bool => $visit->starts_at->copy()->timezone($visit->timezone)->isSameDay(now()->timezone($visit->timezone))
                && $this->viewer->can('viewJourney', $visit->account))
            ->collect();

        $returns = $visits->filter(fn (Appointment $visit): bool => $visit->followsAnother());
        $callbackQuery = $this->callbackQuery();
        $paired = $returns->isEmpty() ? collect() : $this->dueCallbacks((clone $callbackQuery)
            ->whereHas('lead', fn (Builder $lead) => $lead->whereColumn('leads.account_id', 'proposals.account_id')->whereColumn('leads.location_id', 'proposals.location_id'))
            ->whereIn('proposals.account_id', $returns->pluck('account_id')->unique())
            ->where('follow_up_on', '>=', $returns->min(fn (Appointment $visit): string => $visit->starts_at->copy()->timezone($visit->timezone)->toDateString())))
            ->collect()->groupBy(fn (Proposal $proposal): string => self::customerDay($proposal->account_id, $proposal->location_id, $proposal->follow_up_on?->toDateString()));

        $visitGroups = [];
        foreach ($visits as $visit) {
            $local = $visit->starts_at->copy()->timezone($visit->timezone);
            $day = self::customerDay($visit->account_id, $visit->location_id, $local->toDateString());
            $key = $visit->followsAnother() && $paired->has($day) ? $day : $visit->id;
            $visitGroups[$key][] = $visit;
        }

        $selected = array_slice($visitGroups, 0, self::PER_LIST, preserve_keys: true);
        $alreadyShown = $paired->only(array_keys($selected))->collapse()->pluck('id');
        $remaining = [];
        foreach ($this->dueCallbacks($callbackQuery->whereIntegerNotInRaw('proposals.id', $alreadyShown)) as $proposal) {
            $day = self::customerDay($proposal->account_id, $proposal->location_id, $proposal->follow_up_on?->toDateString());
            if (isset($visitGroups[$day]) && $proposal->lead->account_id === $proposal->account_id && $proposal->lead->location_id === $proposal->location_id) {
                $remaining[$day] = $visitGroups[$day];
            } else {
                $remaining['callback-'.$proposal->id] = $proposal;
            }
            if (count($remaining) >= self::PER_LIST) {
                break;
            }
        }

        $tasks = [];
        foreach ($selected + $remaining as $key => $group) {
            if ($group instanceof Proposal) {
                $tasks[] = [
                    'customer' => $group->lead->account->display_name ?? $group->lead->displayName() ?? Lang::string('Inquiry'),
                    'action' => Lang::string('Call about the estimate'),
                    'detail' => $group->follow_up_on?->format('M j').' · '.$group->lead->location?->name,
                    'url' => $this->callbackUrl($group),
                ];

                continue;
            }
            $visit = array_shift($group);
            $task = ['customer' => $visit->account->display_name, ...$this->visitAction($visit)];
            foreach ($group as $otherVisit) {
                $task['otherVisits'][] = $this->visitAction($otherVisit);
            }
            foreach ($paired->get($key, []) as $callback) {
                $task['callbacks'][] = ['label' => Lang::string('Call about :estimate', ['estimate' => $callback->name]), 'url' => $this->callbackUrl($callback)];
            }
            $tasks[] = $task;
        }

        return $tasks;
    }

    /** @return array{action: string, detail: string, url: string} */
    private function visitAction(Appointment $visit): array
    {
        $step = $visit->is($visit->lead->standingAppointment()) ? LeadJourneyStep::for($visit->lead, $this->viewer) : null;

        return [
            'action' => $step['action'] ?? Lang::string('Open sales visit'),
            'detail' => $visit->starts_at->copy()->timezone($visit->timezone)->format('g:i A T').' · '.$visit->location->name,
            'url' => $step['url'] ?? route('customers.journey', ['account' => $visit->account_id, 'lead' => $visit->lead_id, 'appointment' => $visit->id, 'stage' => 'appointment']),
        ];
    }

    private static function customerDay(int $account, int $location, ?string $date): string
    {
        return $account.':'.$location.':'.$date;
    }

    /** @return Builder<Proposal> */
    private function callbackQuery(): Builder
    {
        return Proposal::query()->counted()->where('result', ProposalResult::Pending)
            ->whereDate('follow_up_on', '<=', now()->addDay())
            ->whereHas('lead', fn (Builder $lead) => $lead->visibleTo($this->viewer)->whereIn('location_id', $this->locations(Permission::SalesAccess))
                ->where('assigned_user_id', $this->viewer->id)->whereIn('status', [LeadStatus::AppointmentRun, LeadStatus::AppointmentBooked, LeadStatus::Sold]))
            ->with(['lead.location', 'lead.account'])->orderBy('follow_up_on')->orderBy('id');
    }

    /**
     * @param  Builder<Proposal>  $query
     * @return LazyCollection<int, Proposal>
     */
    private function dueCallbacks(Builder $query): LazyCollection
    {
        return $query->lazy(10)->filter(fn (Proposal $proposal): bool => $this->viewer->can('manageProposals', $proposal->lead)
            && $proposal->follow_up_on?->toDateString() <= ProposalValidity::today($proposal->lead->location)->toDateString());
    }

    private function callbackUrl(Proposal $proposal): string
    {
        $lead = $proposal->lead;
        $url = $lead->account !== null && $this->viewer->can('viewJourney', $lead->account)
            ? route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'estimate']) : route('leads.show', $lead);

        return $url.'#estimate-follow-up-'.$proposal->id;
    }

    /** @return list<Task> */
    private function jobs(): array
    {
        $jobs = Project::query()->standing()->releasedToProduction()->visibleOnJourneyTo($this->viewer)
            ->whereIn('location_id', $this->locations(Permission::ProductionAccess))
            ->where('production_manager_id', $this->viewer->id)->whereHas('handoff')
            ->where('production_state', '!=', ProjectProductionState::SignedOff)->with(['account', 'location'])
            ->orderBy('sold_at')->orderBy('id')->lazy(10);
        $tasks = [];
        foreach ($jobs as $job) {
            $step = JobJourneyStep::for($job, $this->viewer);
            if ($step['url'] !== null) {
                $tasks[] = ['customer' => $job->account->display_name, 'action' => $step['action'], 'detail' => $job->title.' · '.$job->location->name, 'url' => $step['url']];
            }
            if (count($tasks) === self::PER_LIST) {
                break;
            }
        }

        return $tasks;
    }

    /** @return list<Task> */
    private function unclaimedHandoffs(): array
    {
        $locations = $this->viewer->locationsWhere(Permission::ProductionAccess)
            ->filter(fn (Location $location): bool => ($this->context->location === null || $location->is($this->context->location))
                && $this->viewer->holdsRoleAt(Role::ProductionManager, $location));

        $tasks = Project::query()->standing()->releasedToProduction()->whereHas('handoff')->whereNull('production_manager_id')
            ->whereIn('location_id', $locations->modelKeys())->with(['account', 'location'])
            ->orderBy('sold_at')->orderBy('id')->limit(self::PER_LIST)->get()
            ->map(fn (Project $job): array => [
                'customer' => $job->account->display_name,
                'action' => Lang::string('Review handoff'),
                'detail' => $job->title.' · '.$job->location->name.' · '.Lang::string('Unassigned'),
                'url' => JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']),
            ]);

        return array_values($tasks->all());
    }

    /** @return list<Task> */
    private function billing(): array
    {
        $locations = $this->locations(Permission::FinanceAccess);
        $payments = ProjectPayment::query()->where('needs_approval', true)->whereNull('approved_at')->whereNull('reversed_at')
            ->unless($this->viewer->holdsRole(Role::Owner), fn (Builder $payments) => $payments->where(fn (Builder $query) => $query
                ->whereNull('recorded_by')->orWhere('recorded_by', '!=', $this->viewer->id)))
            ->whereHas('project', fn (Builder $jobs) => $jobs->standing()->whereIn('location_id', $locations))
            ->with(['project.account', 'project.location'])->orderBy('received_on')->orderBy('id')->limit(self::PER_LIST)->get();
        $tasks = [];
        foreach ($payments as $payment) {
            $job = $payment->project;
            if ($this->viewer->can('approvePayments', $job)) {
                $tasks[] = ['customer' => $job->account->display_name, 'action' => __('Review the payment'),
                    'detail' => $job->title.' · '.$job->location->name, 'url' => route('projects.show', $job).'#payment-'.$payment->id];
            }
        }
        if (count($tasks) < self::PER_LIST) {
            $jobs = Project::query()->standing()->whereIn('location_id', $locations)->where('production_state', ProjectProductionState::SignedOff)
                ->whereDoesntHave('invoices', fn (Builder $invoices) => $invoices->where('kind', ProjectInvoice::KIND_FINAL)->whereNull('voided_at'))
                ->with(['account', 'location'])->orderBy('sold_at')->orderBy('id')->limit(self::PER_LIST - count($tasks))->get();
            foreach ($jobs as $job) {
                if ($this->viewer->can('recordPayments', $job)) {
                    $tasks[] = ['customer' => $job->account->display_name, 'action' => __('Review final billing'),
                        'detail' => $job->title.' · '.$job->location->name, 'url' => route('projects.show', $job).'#project-step-payments'];
                }
            }
        }

        return $tasks;
    }
}
