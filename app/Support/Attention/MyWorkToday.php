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
use App\Models\ComplianceRequirement;
use App\Models\InsuranceDeductionRate;
use App\Models\Location;
use App\Models\Project;
use App\Models\ProjectAmbassadorObligation;
use App\Models\ProjectHandoff;
use App\Models\ProjectInvoice;
use App\Models\ProjectPayment;
use App\Models\Proposal;
use App\Models\QuickBooksHistory;
use App\Models\User;
use App\Models\WorkPackage;
use App\Models\WorkPackageDailyUpdate;
use App\Support\Access\LocationContext;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Money;
use App\Support\Projects\JobCosting;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\OutstandingBalances;
use App\Support\Projects\PaymentExceptions;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Projects\RoughTimeframe;
use App\Support\Projects\WorkOrder;
use App\Support\Proposals\ProposalValidity;
use App\Support\Sales\VisitContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\LazyCollection;

/**
 * A short preview of the next items a person can act on in their working location.
 *
 * @phpstan-type Task array{customer: string, customerUrl: ?string, action: string, detail: string, url: string, finishUrl?: string, status?: string, state?: ProjectProductionState, crews?: list<array{name: string, dates: ?string}>, visit?: array{time: string, label: string, location: string}, callbacks?: list<array{label: string, url: string}>, otherVisits?: list<array{action: string, detail: string, url: string}>}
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
            $tasks = [...$tasks, ...$this->jobs(), ...$this->unclaimedHandoffs(), ...$this->invoiceFollowUps()];
        }
        if ($this->viewer->hasPermissionIn(Permission::FinanceAccess, $this->context)
            || $this->viewer->hasPermissionIn(Permission::SalesAccess, $this->context)) {
            $tasks = [...$tasks, ...$this->requestedInvoiceEmails()];
        }
        if ($this->viewer->hasPermissionIn(Permission::FinanceAccess, $this->context)) {
            if ($this->viewer->hasPermissionAcrossAllLocations(Permission::FinanceAccess)) {
                $pending = QuickBooksHistory::query()->whereNull('classification')->count();
                if ($pending) {
                    $tasks[] = ['customer' => __('QuickBooks history'), 'customerUrl' => null, 'action' => __('Review classifications'), 'detail' => __('Pending across all companies: :count', ['count' => $pending]), 'url' => route('finance.quickbooks-history')];
                }
            }
            $tasks = [...$tasks, ...$this->billing()];
            $tasks = [...$tasks, ...$this->financeCosting($tasks)];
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
            ->where(fn (Builder $visit) => $visit->where('ends_at', '>', now())->orWhere(fn (Builder $unfinished) => $unfinished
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
            $local = $visit->starts_at->copy()->timezone($visit->timezone);
            if ($local->isSameDay(now()->timezone($visit->timezone))) {
                $task['visit'] = [
                    'time' => $local->format('g:i A T'),
                    'label' => $visit->followsAnother() ? Lang::string('Return visit') : Lang::string('Estimate visit'),
                    'location' => $visit->location->name,
                ];
            }
            foreach ($group as $otherVisit) {
                $task['otherVisits'][] = $this->visitAction($otherVisit);
            }
            foreach ($paired->get($key, []) as $callback) {
                $task['callbacks'][] = ['label' => Lang::string('Call about :estimate', ['estimate' => $callback->name]), 'url' => $this->callbackUrl($callback)];
            }
            $tasks[] = $task;
        }

        return [...$this->visitReports(signed: true), ...$this->unfinishedSalesHandoffs(), ...$tasks, ...$this->visitReports(signed: false)];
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
    private function visitReports(bool $signed): array
    {
        $visits = Appointment::query()->personalReportsDueAt($this->viewer, now())
            ->where('state', $signed ? AppointmentState::Run : AppointmentState::Booked)
            ->unless($signed, fn (Builder $visits) => $visits->whereNull('follows_appointment_id'))
            ->whereIn('location_id', $this->locations(Permission::SalesAccess))->with(['lead', 'account', 'location'])
            ->orderBy('starts_at')->orderBy('id')->limit(self::PER_LIST)->get();
        $tasks = [];
        foreach ($visits as $visit) {
            $tasks[] = [
                'customer' => $visit->account->display_name, 'action' => Lang::string('Finish visit report'),
                'customerUrl' => $this->visitCustomerUrl($visit),
                'detail' => ($signed ? Lang::string('Signed') : Lang::string('Report due')).' · '.$visit->starts_at->copy()->timezone($visit->timezone)->format('M j, g:i A T').' · '.$visit->location->name,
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
            $task = $this->jobTask($job, Lang::string('Complete sales handoff'), route('projects.handoff', $job));
            if ($job->handoff_draft_saved_at !== null) {
                $task['status'] = Lang::string('Draft saved · Continue where you left off');
            }
            $tasks[] = $task;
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

    /** @return Builder<Project> */
    public function awaitingCosts(): Builder
    {
        $locations = $this->viewer->locationsWhere(Permission::ProductionAccess)
            ->filter(fn (Location $location): bool => ($this->context->isAllLocations || $this->context->is($location))
                && $this->viewer->hasPermissionAt(Permission::ViewProjects, $location)
                && $this->viewer->hasPermissionAt(Permission::ViewPayouts, $location));

        return Project::query()->standing()->whereIn('location_id', $locations->modelKeys())
            ->where('production_manager_id', $this->viewer->id)
            ->where('production_state', ProjectProductionState::SignedOff)
            ->whereDoesntHave('jobCostingSteps');
    }

    /** @return list<Task> */
    private function jobs(): array
    {
        $cutoffs = $this->productionDays(daysAhead: 1);
        $firstDue = WorkPackage::query()->selectRaw('coalesce(min(work_packages.scheduled_first_day), ?)', ['9999-12-31'])
            ->whereColumn('work_packages.project_id', 'projects.id')->whereNull('work_started_on')->whereNull('work_finished_on')
            ->whereHas('currentAward')->where(fn (Builder $day) => self::matchCrewStartDay($day, $cutoffs, '<'));
        $jobs = Project::query()->standing()->releasedToProduction()->visibleOnJourneyTo($this->viewer)
            ->whereIn('location_id', $this->locations(Permission::ProductionAccess))
            ->where('production_manager_id', $this->viewer->id)->whereHas('handoff')
            ->where(fn (Builder $open) => $open->where('production_state', '!=', ProjectProductionState::SignedOff)
                ->orWhereDoesntHave('jobCostingSteps')
                ->orWhere(fn (Builder $obligations) => $obligations
                    ->whereHas('latestCostingStep', fn (Builder $step) => $step->where('kind', JobCosting::APPROVED))
                    ->whereHas('ambassadorObligations', fn (Builder $items) => $items->where('state', ProjectAmbassadorObligation::OPEN))))
            ->with(['account', 'location', 'latestCostingStep'])
            ->orderBy($firstDue)->orderBy('sold_at')->orderBy('id');
        $tasks = [];
        $requirements = null;
        $rates = null;
        $rateOn = static function (CarbonImmutable $day) use (&$rates): ?InsuranceDeductionRate {
            $rates ??= InsuranceDeductionRate::query()->orderByDesc('effective_on')->orderByDesc('id')->get();

            return $rates->first(fn (InsuranceDeductionRate $rate): bool => $rate->effective_on->lessThanOrEqualTo($day));
        };
        $jobs->chunk(25, function ($batch) use (&$tasks, &$requirements, $rateOn): bool {
            $active = $batch->filter(fn (Project $job): bool => in_array($job->production_state, [ProjectProductionState::Scheduled, ProjectProductionState::InProgress], true));
            $active->load(['workPackages' => fn ($packages) => $packages->withCount('revisions')->with('currentAward.subcontractor.locations')]);
            $scheduled = $active->filter(fn (Project $job): bool => $job->production_state === ProjectProductionState::Scheduled);
            $futureOnly = $scheduled->filter(function (Project $job): bool {
                $today = RoughTimeframe::today($job->location);
                $remaining = $job->workPackages->reject(fn (WorkPackage $package): bool => $package->hasFinished());

                return $remaining->isNotEmpty() && $remaining->every(fn (WorkPackage $package): bool => ! $package->hasStarted()
                    && $package->currentAward !== null && $package->isScheduled() && $package->scheduled_first_day?->greaterThan($today) === true);
            });
            if ($futureOnly->isNotEmpty()) {
                $futureOnly->loadMissing(['colorSpecifications' => fn ($colors) => $colors->limit(1),
                    'workPackages.currentAward.subcontractor.complianceRecords',
                    'workPackages.workOrdersSent' => fn ($sent) => $sent->limit(1)]);
                $requirements ??= ComplianceRequirement::query()->active()->ordered()->get();
            }
            foreach ($batch as $job) {
                if ($futureOnly->contains($job) && WorkOrder::nextForCrew($job, $job->workPackages, true, requirements: $requirements, rateOn: $rateOn) === null) {
                    continue;
                }
                $step = $job->production_state === ProjectProductionState::SignedOff
                    ? JobJourneyStep::costingStep($job, $this->viewer) : JobJourneyStep::for($job, $this->viewer);
                if ($step !== null && $step['url'] !== null && ! isset($step['upcomingStart']) && ! ($step['updatedToday'] ?? false)) {
                    $task = $this->jobTask($job, $step['action'], $step['url']);
                    $task['state'] = $job->production_state;
                    $task['status'] = $step['detail'];
                    if ($active->contains($job)) {
                        foreach ($job->workPackages as $package) {
                            $crew = $package->currentAward?->subcontractor;
                            if (! $package->hasFinished() && $crew !== null && $this->viewer->can('view', $crew)) {
                                $task['crews'][] = ['name' => $crew->business_name,
                                    'dates' => $package->isScheduled() ? $package->scheduled_first_day?->format('M j').' – '.$package->scheduled_last_day?->format('M j') : null];
                            }
                        }
                    }
                    if (isset($step['progressPackage'])) {
                        $task['status'] = $step['progressPackage']['name'];
                        $task['finishUrl'] = self::finishUrl($job, $step['progressPackage']['id']);
                    }
                    $tasks[] = $task;
                }
                if (count($tasks) === self::PER_LIST) {
                    return false;
                }
            }

            return true;
        });

        return $tasks;
    }

    /** @return list<array{customer: string, package: string, location: string, date: string, url: string, crew: ?string}> */
    public function crewStarts(bool $today): array
    {
        if (! $this->viewer->hasPermissionIn(Permission::ProductionAccess, $this->context)) {
            return [];
        }

        $cutoffs = $this->productionDays(daysAhead: $today ? 0 : 1);
        if ($cutoffs === []) {
            return [];
        }

        $packages = WorkPackage::query()->whereNull('work_started_on')->whereNull('work_finished_on')->whereHas('currentAward')
            ->whereHas('project', fn (Builder $job) => $job->standing()->releasedToProduction()->visibleOnJourneyTo($this->viewer)
                ->where('production_manager_id', $this->viewer->id)->whereHas('handoff')
                ->where(fn (Builder $day) => self::matchCrewStartDay($day, $cutoffs, $today ? '=' : '>=')))
            ->with(['project.location', 'project.account', 'currentAward.subcontractor.locations'])
            ->orderBy('scheduled_first_day')->orderBy('arrival_from')->orderBy('id')->limit(self::PER_LIST)->get();
        $starts = [];
        foreach ($packages as $package) {
            if ($package->scheduled_first_day === null) {
                continue;
            }
            $job = $package->project;
            $crew = $package->currentAward?->subcontractor;
            $starts[] = [
                'customer' => $job->customerAndJobNumber(), 'package' => $package->name, 'location' => $job->location->name,
                'date' => $today ? ($package->arrivalWindowForCrew() ?? Lang::string('Today')) : JobJourneyStep::crewStartLabel($package->scheduled_first_day, RoughTimeframe::today($job->location)),
                'crew' => $crew !== null && $this->viewer->can('view', $crew) ? $crew->business_name : null,
                'url' => route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'stage' => 'production', 'queue' => 'home']).'#work-schedule-'.$package->id,
            ];
        }

        return $starts;
    }

    /** @return Builder<WorkPackageDailyUpdate> Crew updates the assigned manager can act on in the current location. */
    public function assignedCrewUpdates(): Builder
    {
        $locations = $this->viewer->hasPermissionIn(Permission::ProductionAccess, $this->context)
            ? $this->locations(Permission::ProductionAccess) : [];

        return WorkPackageDailyUpdate::query()
            ->whereHas('workPackage.project', fn (Builder $jobs) => $jobs->standing()->releasedToProduction()->visibleOnJourneyTo($this->viewer)
                ->whereIn('location_id', $locations)->where('production_manager_id', $this->viewer->id))
            ->with(['workPackage.project.account', 'workPackage.project.location']);
    }

    /** @return list<array{customer:string, package:string, author:string, url:string, finishUrl:?string}> */
    public function updatedCrewsToday(): array
    {
        if (! $this->viewer->hasPermissionIn(Permission::ProductionAccess, $this->context)) {
            return [];
        }

        $days = $this->productionDays();
        if ($days === []) {
            return [];
        }

        $packages = WorkPackage::query()->whereNotNull('work_started_on')->whereNull('work_finished_on')
            ->whereDoesntHave('dailyUpdates', fn (Builder $entries) => $entries->openBlockers())
            ->whereHas('project', fn (Builder $job) => $job->standing()->releasedToProduction()->visibleOnJourneyTo($this->viewer)
                ->where('production_manager_id', $this->viewer->id)->whereHas('handoff'))
            ->where(function (Builder $query) use ($days): void {
                foreach ($days as $day => $locations) {
                    $query->orWhere(fn (Builder $local) => $local->whereHas('project', fn (Builder $job) => $job->whereIn('location_id', $locations))
                        ->whereHas('latestDailyUpdate', fn (Builder $update) => $update->whereDate('work_day', $day)));
                }
            })
            ->with(['project.account', 'project.location', 'currentAward', 'latestDailyUpdate'])->withMax('dailyUpdates', 'id')
            ->orderByDesc('daily_updates_max_id')->limit(self::PER_LIST)->get();
        $rows = [];
        foreach ($packages as $package) {
            if ($package->latestDailyUpdate !== null) {
                $job = $package->project;
                $rows[] = ['customer' => $job->customerAndJobNumber(), 'package' => $package->name, 'author' => $package->latestDailyUpdate->recorded_by_name,
                    'url' => route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'stage' => 'production', 'queue' => 'home']).'#work-progress-'.$package->id,
                    'finishUrl' => $this->crewFinishUrl($package)];
            }
        }

        return $rows;
    }

    public function crewFinishUrl(WorkPackage $package): ?string
    {
        return $package->hasStarted() && ! $package->hasFinished() && $package->currentAward !== null
            && $this->viewer->can('managePreProduction', $package->project)
            ? self::finishUrl($package->project, $package->id) : null;
    }

    private static function finishUrl(Project $job, int $packageId): string
    {
        return route('customers.journey', ['account' => $job->account_id, 'project' => $job->id, 'stage' => 'production',
            'finish_package' => $packageId, 'queue' => 'home']).'#work-progress-'.$packageId;
    }

    /** @return array<string, list<int>> Visible Location IDs grouped by their local calendar date. */
    private function productionDays(int $daysAhead = 0): array
    {
        $locations = $this->context->location === null
            ? $this->viewer->locationsWhere(Permission::ProductionAccess)
            : [$this->context->location];
        $cutoffs = [];
        foreach ($locations as $location) {
            $cutoffs[RoughTimeframe::today($location)->addDays($daysAhead)->toDateString()][] = $location->id;
        }

        return $cutoffs;
    }

    /**
     * @param  Builder<WorkPackage>|Builder<Project>  $day
     * @param  array<string, list<int>>  $cutoffs
     */
    private static function matchCrewStartDay(Builder $day, array $cutoffs, string $operator): void
    {
        foreach ($cutoffs as $date => $locations) {
            $day->orWhere(fn (Builder $branch) => $branch->whereIn('projects.location_id', $locations)
                ->whereDate('work_packages.scheduled_first_day', $operator, $date));
        }
    }

    /** @return Task */
    private function jobTask(Project $job, string $action, string $url): array
    {
        return ['customer' => $job->customerAndJobNumber(), 'customerUrl' => $this->projectCustomerUrl($job), 'action' => $action,
            'detail' => $job->title.' · '.$job->location->name, 'url' => ProjectQueueReturn::carry($url, ['queue' => 'home'])];
    }

    /** @return list<Task> */
    private function invoiceFollowUps(): array
    {
        $jobs = Project::query()->standing()->visibleOnJourneyTo($this->viewer)
            ->whereIn('location_id', $this->locations(Permission::ProductionAccess))
            ->where('production_manager_id', $this->viewer->id)
            ->whereHas('invoices', fn (Builder $invoices) => $invoices->where('kind', ProjectInvoice::KIND_FINAL)
                ->whereNull('voided_at')->where('sent_on', '>=', now()->subDays(Payments::COLLECTIONS_DAYS)->toDateString()))
            ->with(['account', 'location']);

        $byDay = [];
        foreach (OutstandingBalances::finals($jobs) as $standing) {
            $job = $standing->project;
            $date = $standing->nextFollowUpOn();
            $invoice = $standing->final();
            if ($date === null || $invoice === null || ! $this->viewer->can('recordPayments', $job)
                || $invoice->canReviewDelivery($this->viewer, $job) || ($invoice->awaitsEmail() && $invoice->isSender($this->viewer, $job))) {
                continue;
            }

            $task = $this->jobTask($job, __('Follow up on invoice #:number', ['number' => $invoice->number]), JobJourneyStep::paymentsUrl($job, $invoice));
            $task['status'] = implode(' · ', array_filter([__('Follow up :date', ['date' => $date->format('M j')]), $standing->balance(), $invoice->quickBooksDeliveryStatus()]));
            if ($invoice->awaitsEmail()) {
                $task['action'] = __('View invoice #:number', ['number' => $invoice->number]);
                $task['status'] .= ' · '.__('Sender: :owner', ['owner' => $invoice->senderLabel($job)]);
            }
            $byDay[$date->toDateString()][] = $task;
        }
        ksort($byDay);

        return array_merge([], ...array_values($byDay));
    }

    /** @return list<Task> */
    private function requestedInvoiceEmails(): array
    {
        $finance = $this->viewer->hasPermissionIn(Permission::FinanceAccess, $this->context) ? $this->locations(Permission::FinanceAccess) : [];
        $sales = $this->viewer->hasPermissionIn(Permission::SalesAccess, $this->context) ? $this->locations(Permission::SalesAccess) : [];
        $invoices = ProjectInvoice::query()->whereNull('quickbooks_emailed_at')->whereNull('voided_at')
            ->where(fn (Builder $query) => $query->whereNotNull('quickbooks_delivery_attempt_id')
                ->orWhere(fn (Builder $requested) => $requested->where('kind', ProjectInvoice::KIND_FINAL)->whereNotNull('requested_email')))
            ->whereHas('project', fn (Builder $jobs) => $jobs->standing()->where(fn (Builder $visible) => $visible
                ->whereIn('location_id', $finance)->orWhere(fn (Builder $mine) => $mine
                ->whereIn('location_id', $sales)->where('salesperson_id', $this->viewer->id))))
            ->with(['project.location', 'project.account', 'recorder.accessGrants'])->orderBy('id')->get();

        $tasks = [];
        foreach ($invoices as $invoice) {
            $job = $invoice->project;
            if ($invoice->canReviewDelivery($this->viewer, $job)) {
                $task = $this->jobTask($job, __('Check invoice email'), JobJourneyStep::paymentsUrl($job, $invoice));
                $task['status'] = $invoice->quickBooksDeliverySummary();
                $tasks[] = $task;
            } elseif ($invoice->awaitsEmail() && $invoice->isSender($this->viewer, $job)) {
                $task = $this->jobTask($job, __('Send invoice'), JobJourneyStep::paymentsUrl($job, $invoice));
                $task['status'] = __('Invoice #:number', ['number' => $invoice->number]).' · '.$invoice->quickBooksDeliveryStatus().' · '.__('Sender: :owner', ['owner' => $invoice->senderLabel($job)]);
                $tasks[] = $task;
            }
        }

        return $tasks;
    }

    /**
     * @param  list<Task>  $alreadyShown
     * @return list<Task>
     */
    private function financeCosting(array $alreadyShown): array
    {
        $actionUrls = array_column($alreadyShown, 'url');
        $jobs = Project::query()->standing()->where('production_state', ProjectProductionState::SignedOff)
            ->whereIn('location_id', $this->locations(Permission::FinanceAccess))
            ->whereHas('latestCostingStep', fn (Builder $step) => $step->whereIn('kind', [JobCosting::SUBMITTED, JobCosting::REOPENED, JobCosting::APPROVED]))
            ->whereHas('invoices', fn (Builder $invoices) => $invoices->where('kind', ProjectInvoice::KIND_FINAL)->whereNull('voided_at'))
            ->with(['account', 'location', 'latestCostingStep'])->orderBy('sold_at')->orderBy('id')->lazy(10);
        $tasks = [];
        foreach ($jobs as $job) {
            $step = JobJourneyStep::costingStep($job, $this->viewer);
            if ($step !== null && $step['url'] !== null) {
                $task = $this->jobTask($job, $step['action'], $step['url']);
                if (! in_array($task['url'], $actionUrls, true)) {
                    $tasks[] = $task;
                }
            }
            if (count($tasks) === self::PER_LIST) {
                break;
            }
        }

        return $tasks;
    }

    /** @return Task */
    private function pendingInvoiceTask(Project $job): array
    {
        $step = JobJourneyStep::financeHandoff($job, false);
        if ($step === null || $step['url'] === null) {
            return $this->jobTask($job, __('Review final billing'), JobJourneyStep::paymentsUrl($job));
        }

        return [...$this->jobTask($job, __('Review invoice and margin'), $step['url']), 'status' => $step['detail']];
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
                'customer' => $job->customerAndJobNumber(),
                'customerUrl' => JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']),
                'action' => $job->proposal->getAttribute('agreement_exists') ? Lang::string('Review signed scope') : Lang::string('Review handoff'),
                'detail' => Lang::string('Handoff from :name', ['name' => $job->handoff->completed_by_name ?? $job->salesperson_name ?? Lang::string('Sales')]).' · '.$job->title.' · '.$job->location->name,
                'status' => $job->awaiting_deposit ? Payments::for($job)->depositHoldLabel() : Lang::string('Ready to take'),
                'url' => JobJourneyStep::reviewHandoffUrl($job, ['queue' => 'home']),
            ]);

        return array_values($tasks->all());
    }

    /**
     * Show Finance deposits still needing action. Pending receipts already have
     * their own review or exception path and must not prompt a second collection.
     *
     * @param  list<int>  $locations
     * @return list<Task>
     */
    private function heldDeposits(array $locations): array
    {
        $jobs = Project::query()->standing()->whereIn('location_id', $locations)
            ->where('production_state', ProjectProductionState::NewFromSales)
            ->where('awaiting_deposit', true)
            ->whereDoesntHave('payments', fn (Builder $payments) => $payments->whereNull('reversed_at')
                ->where(fn (Builder $open) => $open->whereNotNull('posting_missing_at')
                    ->orWhere('outcome', ProjectPayment::CONFLICT)
                    ->orWhere(fn (Builder $pending) => $pending->where('needs_approval', true)->whereNull('approved_at'))))
            ->whereDoesntHave('invoices', fn (Builder $invoices) => $invoices->whereNull('voided_at')
                ->whereNotNull('quickbooks_delivery_attempt_id')->whereNull('quickbooks_emailed_at'))
            ->withExists(['invoices as has_deposit_invoice' => fn (Builder $invoices) => $invoices
                ->whereNull('voided_at')->where('kind', ProjectInvoice::KIND_DEPOSIT)])
            ->with(['account', 'location'])->orderBy('has_deposit_invoice')->orderBy('sold_at')->orderBy('id')->limit(self::PER_LIST)->get();

        $tasks = [];
        foreach (Payments::forJobs($jobs) as $standing) {
            $job = $standing->project;
            if ($this->viewer->cannot('recordPayments', $job)) {
                continue;
            }

            $action = $standing->deposit() === null ? __('Prepare deposit invoice') : __('Check deposit balance');
            $task = $this->jobTask($job, $action, JobJourneyStep::paymentsUrl($job, $standing->deposit()));
            $task['status'] = $standing->deposit() === null
                ? __('Finance to prepare the :amount deposit invoice.', ['amount' => Money::format($standing->requiredDepositCents())])
                : $standing->depositHoldLabel();
            $tasks[] = $task;
        }

        return $tasks;
    }

    /** @return list<Task> */
    private function billing(): array
    {
        $locations = $this->locations(Permission::FinanceAccess);
        $payments = ProjectPayment::query()->readyForApproval()
            ->unless($this->viewer->holdsRole(Role::Owner), fn (Builder $payments) => $payments->where(fn (Builder $query) => $query
                ->whereNull('recorded_by')->orWhere('recorded_by', '!=', $this->viewer->id)))
            ->whereHas('project', fn (Builder $jobs) => $jobs->standing()->whereIn('location_id', $locations))
            ->with(['project.account', 'project.location'])->orderBy('received_on')->orderBy('id')->limit(self::PER_LIST)->get();
        $tasks = [];
        $exceptions = PaymentExceptions::forLocations($locations)->with(['project.account', 'project.location'])->limit(self::PER_LIST)->get();
        foreach ($exceptions as $payment) {
            $job = $payment->project;
            if ($this->viewer->can('approvePayments', $job)) {
                $task = $this->jobTask($job, PaymentExceptions::action($payment), JobJourneyStep::paymentsUrl($job, $payment));
                $task['status'] = $payment->amount().' · '.__($payment->methodLabel());
                $tasks[] = $task;
            }
        }
        foreach ($payments as $payment) {
            $job = $payment->project;
            if ($this->viewer->can('approvePayments', $job)) {
                $task = $this->jobTask($job, __('Review the payment'), JobJourneyStep::paymentsUrl($job, $payment));
                $task['status'] = $payment->amount().' · '.__($payment->methodLabel()).' · '.__('Received :date', ['date' => $payment->received_on->format('M j, Y')]);
                $tasks[] = $task;
            }
        }
        $tasks = [...$tasks, ...$this->heldDeposits($locations)];
        $jobs = Project::query()->standing()->whereIn('location_id', $locations)->where('production_state', ProjectProductionState::SignedOff)
            ->whereDoesntHave('invoices', fn (Builder $invoices) => $invoices->where('kind', ProjectInvoice::KIND_FINAL)->whereNull('voided_at'))
            ->with(['account', 'location', 'latestCostingStep'])->orderBy('sold_at')->orderBy('id')->lazy(50);
        foreach ($jobs as $job) {
            if ($this->viewer->can('recordPayments', $job)) {
                $tasks[] = $this->pendingInvoiceTask($job);
            }
        }

        return $tasks;
    }
}
