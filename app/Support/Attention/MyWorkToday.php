<?php

namespace App\Support\Attention;

use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Enums\ProposalResult;
use App\Enums\Role;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectAmbassadorObligation;
use App\Models\ProjectHandoff;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Models\Proposal;
use App\Models\User;
use App\Support\Access\LocationContext;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Projects\JobCosting;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Proposals\ProposalValidity;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\LazyCollection;

/**
 * A short preview of the next items a person can act on in their working location.
 *
 * @phpstan-type Task array{customer: string, customerUrl: ?string, action: string, detail: string, url: string, status?: string, callbacks?: list<array{label: string, url: string}>, otherVisits?: list<array{action: string, detail: string, url: string}>}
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
            $tasks = [...$tasks, ...$this->financeCosting(array_column($tasks, 'customerUrl'))];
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
            ->where('starts_at', '<', now()->addDay())
            ->where(fn (Builder $visit) => $visit->where('ends_at', '>=', now())->orWhere(fn (Builder $unfinished) => $unfinished
                ->whereNotNull('follows_appointment_id')->whereHas('lead', fn (Builder $lead) => $lead->where('status', LeadStatus::AppointmentBooked))))
            ->whereHas('lead', fn (Builder $lead) => $lead->visibleTo($this->viewer)
                ->where('assigned_user_id', $this->viewer->id)
                ->whereColumn('leads.account_id', 'appointments.account_id')->whereColumn('leads.location_id', 'appointments.location_id'))
            ->with(['lead', 'account', 'location'])->orderBy('starts_at')->orderBy('id')->lazy(10)
            ->filter(fn (Appointment $visit): bool => ($visit->starts_at->copy()->timezone($visit->timezone)->isSameDay(now()->timezone($visit->timezone))
                || ($visit->followsAnother() && $visit->lead->status === LeadStatus::AppointmentBooked
                    && $visit->starts_at->isPast() && $this->viewer->can('closeOutAppointment', [$visit->lead, $visit])))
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

        $earlierDays = array_filter($visitGroups, fn (array $group): bool => ! $group[0]->starts_at->copy()->timezone($group[0]->timezone)->isSameDay(now()->timezone($group[0]->timezone)));
        $selected = array_slice(array_diff_key($visitGroups, $earlierDays), 0, self::PER_LIST, preserve_keys: true)
            + array_slice($earlierDays, 0, self::PER_LIST, preserve_keys: true);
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
                    'customerUrl' => $this->inquiryUrl($group->lead->account, $group->lead_id, ['stage' => 'estimate', 'queue' => 'home']),
                    'action' => Lang::string('Call about the estimate'),
                    'detail' => $group->follow_up_on?->format('M j').' · '.$group->lead->location?->name,
                    'url' => $this->callbackUrl($group),
                ];

                continue;
            }
            $visit = array_shift($group);
            $task = ['customer' => $visit->account->display_name, 'customerUrl' => $this->visitCustomerUrl($visit), ...$this->visitAction($visit)];
            foreach ($group as $otherVisit) {
                $task['otherVisits'][] = $this->visitAction($otherVisit);
            }
            foreach ($paired->get($key, []) as $callback) {
                $task['callbacks'][] = ['label' => Lang::string('Call about :estimate', ['estimate' => $callback->name]), 'url' => $this->callbackUrl($callback)];
            }
            $tasks[] = $task;
        }

        return [...$this->signedVisitReports(), ...$this->unfinishedSalesHandoffs(), ...$tasks];
    }

    /** @return array{action: string, detail: string, url: string} */
    private function visitAction(Appointment $visit): array
    {
        $local = $visit->starts_at->copy()->timezone($visit->timezone);
        $detail = ($visit->followsAnother() ? Lang::string('Return visit').' · ' : '').$local->format('M j, g:i A T').' · '.$visit->location->name;
        $step = LeadJourneyStep::forVisit($visit->lead, $visit, $this->viewer);

        return [
            'action' => $step['action'] ?? Lang::string('Open sales visit'),
            'detail' => $detail,
            'url' => $step['url'] ?? route('customers.journey', ['account' => $visit->account_id, 'lead' => $visit->lead_id, 'appointment' => $visit->id, 'stage' => 'appointment']),
        ];
    }

    /** @return list<Task> */
    private function signedVisitReports(): array
    {
        $visits = Appointment::query()->personalReportsDueAt($this->viewer, now())->where('state', AppointmentState::Run)
            ->whereIn('location_id', $this->locations(Permission::SalesAccess))->with(['lead', 'account', 'location'])
            ->orderBy('starts_at')->orderBy('id')->limit(self::PER_LIST)->get();
        $tasks = [];
        foreach ($visits as $visit) {
            $tasks[] = [
                'customer' => $visit->account->display_name, 'action' => Lang::string('Finish visit report'),
                'customerUrl' => $this->visitCustomerUrl($visit),
                'detail' => Lang::string('Signed').' · '.$visit->starts_at->copy()->timezone($visit->timezone)->format('M j, g:i A T').' · '.$visit->location->name,
                'url' => route('leads.report', [$visit->lead, $visit]),
            ];
        }

        return $tasks;
    }

    /** @return list<Task> */
    private function unfinishedSalesHandoffs(): array
    {
        $jobs = Project::query()->standing()->whereDoesntHave('handoff')
            ->where('salesperson_id', $this->viewer->id)->whereIn('location_id', $this->locations(Permission::SalesAccess))
            ->where('production_state', ProjectProductionState::NewFromSales)
            ->with(['account', 'location', 'lead.location', 'proposal.agreement.appointment.location'])
            ->orderBy('sold_at')->orderBy('id')->lazy(10);
        $tasks = [];
        foreach ($jobs as $job) {
            if ($this->viewer->cannot('completeHandoff', $job) || VisitContext::signedReportForHandoff($job, $this->viewer) !== null) {
                continue;
            }
            $tasks[] = [
                'customer' => $job->account->display_name, 'action' => Lang::string('Complete sales handoff'),
                'customerUrl' => $this->projectCustomerUrl($job),
                'detail' => $job->title.' · '.$job->location->name, 'url' => route('projects.handoff', $job),
            ];
            if (count($tasks) === self::PER_LIST) {
                break;
            }
        }

        return $tasks;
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
        $url = $this->inquiryUrl($lead->account, $lead->id, ['stage' => 'estimate']) ?? route('leads.show', $lead);

        return $url.'#estimate-follow-up-'.$proposal->id;
    }

    /** @param array<string, int|string> $context */
    private function inquiryUrl(?Account $account, int $leadId, array $context): ?string
    {
        return $account !== null && $this->viewer->can('viewJourney', $account)
            ? route('customers.journey', ['account' => $account, 'lead' => $leadId, ...$context]) : null;
    }

    private function visitCustomerUrl(Appointment $visit): ?string
    {
        return $this->inquiryUrl($visit->account, $visit->lead_id, ['appointment' => $visit->id, 'queue' => 'home']);
    }

    private function projectCustomerUrl(Project $job): ?string
    {
        return $this->viewer->can('viewOnJourney', [$job, $job->account_id])
            ? route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'queue' => 'home']) : null;
    }

    /** @return list<Task> */
    private function jobs(): array
    {
        $jobs = Project::query()->standing()->releasedToProduction()->visibleOnJourneyTo($this->viewer)
            ->whereIn('location_id', $this->locations(Permission::ProductionAccess))
            ->where('production_manager_id', $this->viewer->id)->whereHas('handoff')
            ->where(fn (Builder $open) => $open->where('production_state', '!=', ProjectProductionState::SignedOff)
                ->orWhereDoesntHave('jobCostingSteps')
                ->orWhere(fn (Builder $obligations) => $obligations
                    ->whereHas('latestCostingStep', fn (Builder $step) => $step->where('kind', JobCosting::APPROVED))
                    ->whereHas('ambassadorObligations', fn (Builder $items) => $items->where('state', ProjectAmbassadorObligation::OPEN))))
            ->with(['account', 'location', 'latestCostingStep'])
            ->orderBy('sold_at')->orderBy('id')->lazy(10);
        $tasks = [];
        foreach ($jobs as $job) {
            $step = $job->production_state === ProjectProductionState::SignedOff
                ? JobJourneyStep::costingStep($job, $this->viewer) : JobJourneyStep::for($job, $this->viewer);
            if ($step !== null && $step['url'] !== null) {
                $tasks[] = $this->jobTask($job, $step['action'], $step['url']);
            }
            if (count($tasks) === self::PER_LIST) {
                break;
            }
        }

        return $tasks;
    }

    /** @return Task */
    private function jobTask(Project $job, string $action, string $url): array
    {
        return ['customer' => $job->account->display_name, 'customerUrl' => $this->projectCustomerUrl($job), 'action' => $action,
            'detail' => $job->title.' · '.$job->location->name, 'url' => ProjectQueueReturn::carry($url, ['queue' => 'home'])];
    }

    /**
     * @param  list<string|null>  $alreadyShown
     * @return list<Task>
     */
    private function financeCosting(array $alreadyShown): array
    {
        $jobs = Project::query()->standing()->where('production_state', ProjectProductionState::SignedOff)
            ->whereIn('location_id', $this->locations(Permission::FinanceAccess))
            ->whereHas('latestCostingStep', fn (Builder $step) => $step->whereIn('kind', [JobCosting::SUBMITTED, JobCosting::REOPENED, JobCosting::APPROVED]))
            ->with(['account', 'location', 'latestCostingStep'])->orderBy('sold_at')->orderBy('id')->lazy(10);
        $tasks = [];
        foreach ($jobs as $job) {
            if (in_array($this->projectCustomerUrl($job), $alreadyShown, true)) {
                continue;
            }
            $step = JobJourneyStep::costingStep($job, $this->viewer);
            if ($step !== null && $step['url'] !== null) {
                $tasks[] = $this->jobTask($job, $step['action'], $step['url']);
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

        $tasks = Project::query()->unclaimedHandoffs()
            ->whereIn('location_id', $locations->modelKeys())->with(['account', 'location', 'handoff', 'proposal' => fn ($proposal) => $proposal->withExists('agreement')])
            ->orderBy('projects.awaiting_deposit')
            ->orderByDesc(ProjectHandoff::query()->select('completed_at')->whereColumn('project_id', 'projects.id'))
            ->orderByDesc('id')->limit(self::PER_LIST)->get()
            ->map(fn (Project $job): array => [
                'customer' => $job->account->display_name,
                'customerUrl' => JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']),
                'action' => $job->proposal->getAttribute('agreement_exists') ? Lang::string('Review signed scope') : Lang::string('Review handoff'),
                'detail' => Lang::string('Handoff from :name', ['name' => $job->handoff->completed_by_name ?? $job->salesperson_name ?? Lang::string('Sales')]).' · '.$job->title.' · '.$job->location->name,
                'status' => $job->awaiting_deposit ? Payments::for($job)->depositHoldLabel() : Lang::string('Ready to take'),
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
                    'customerUrl' => $this->projectCustomerUrl($job),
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
                        'customerUrl' => $this->projectCustomerUrl($job),
                        'detail' => $job->title.' · '.$job->location->name, 'url' => route('projects.show', $job).'#project-step-payments'];
                }
            }
        }

        return $tasks;
    }
}
