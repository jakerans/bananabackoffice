<?php

use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Models\Location;
use App\Models\Project;
use App\Models\Subcontractor;
use App\Models\WarrantyCase;
use App\Models\WorkPackage;
use App\Models\WorkPackageAward;
use App\Models\WorkPackageWindow;
use App\Support\Access\CurrentLocation;
use App\Support\Projects\CrewBookings;
use App\Support\Projects\NeedsDatesSoon;
use App\Support\Projects\Readiness;
use App\Support\Projects\RoughTimeframe;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Production > Schedule (docs/slice-11-schedule-plan.md, step 11c;
 * product-architecture.md, 6.5; decision 144, questions 8 and 9): the work
 * booked at one Location, week by week, and the ready jobs that need their
 * dates soon.
 *
 * Overlap warnings are advisory. Dates are confirmed and changed on the job.
 *
 * A person sees the Locations where they may see Projects. What the browser
 * asks for is checked against that.
 */
return new #[Title('Schedule')] class extends Component {
    /** How many weeks are shown at once: the six of the utilization measure (decision 133). */
    public const int WEEKS = 6;

    /** The most packages shown in one view. More than this is said, not hidden. */
    public const int LIMIT = 300;

    #[Url(as: 'location')]
    public ?int $locationId = null;

    /** The selected day in the location's calendar. */
    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'view')]
    public string $show = 'list';

    #[Url(as: 'crew')]
    public ?int $crewId = null;

    #[Url]
    public string $status = '';

    #[Url]
    public bool $mine = false;

    public bool $allUnscheduled = false;

    public function mount(): void
    {
        $this->authorize(Permission::ProductionAccess);

        $this->locationId = $this->location?->id;
    }

    public function hydrate(): void
    {
        $this->authorize(Permission::ProductionAccess);
    }

    /**
     * The Locations whose Projects this person may see.
     *
     * @return Collection<int, Location>
     */
    #[Computed]
    public function locations(): Collection
    {
        return Auth::user()->locationsWhere(Permission::ProductionAccess)->sortBy('name')->values();
    }

    /**
     * The Location shown: the one asked for if this person may see it,
     * otherwise the one they are working in, otherwise the first they may see.
     */
    #[Computed]
    public function location(): ?Location
    {
        $working = app(CurrentLocation::class)->context(Auth::user())?->location;

        return $this->locations->firstWhere('id', $this->locationId)
            ?? ($working === null ? null : $this->locations->firstWhere('id', $working->id))
            ?? $this->locations->first();
    }

    /**
     * The Monday of this week, in the Location's calendar.
     */
    #[Computed]
    public function thisWeek(): CarbonImmutable
    {
        return RoughTimeframe::today($this->location)->startOfWeek(CarbonImmutable::MONDAY);
    }

    #[Computed]
    public function selectedDay(): CarbonImmutable
    {
        $asked = preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $this->from) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $this->from, 'UTC') : null;

        return $asked instanceof CarbonImmutable && $asked->format('Y-m-d') === $this->from
            ? $asked
            : RoughTimeframe::today($this->location);
    }

    #[Computed]
    public function firstDay(): CarbonImmutable
    {
        return match ($this->show) {
            'day' => $this->selectedDay,
            'month' => $this->selectedDay->startOfMonth(),
            default => $this->selectedDay->startOfWeek(CarbonImmutable::MONDAY),
        };
    }

    #[Computed]
    public function lastDay(): CarbonImmutable
    {
        return match ($this->show) {
            'day' => $this->firstDay,
            'week' => $this->firstDay->addDays(6),
            'month' => $this->firstDay->endOfMonth()->startOfDay(),
            default => $this->firstDay->addWeeks(self::WEEKS)->subDay(),
        };
    }

    /** @return Builder<Project> */
    private function jobs(): Builder
    {
        return Project::query()->standing()->releasedToProduction()->where('location_id', $this->location->id ?? 0);
    }

    /** @return Collection<int, Subcontractor> */
    #[Computed]
    public function crews(): Collection
    {
        $work = WorkPackage::query()->whereIn('project_id', $this->jobs()->select('id'));

        return Subcontractor::query()
            ->whereIn('id', WorkPackageAward::query()->whereNull('ended_at')->whereIn('work_package_id', $work->select('id'))->select('subcontractor_id'))
            ->orWhereIn('id', WarrantyCase::query()->whereIn('project_id', $this->jobs()->select('id'))
                ->whereIn('state', [WarrantyCase::SCHEDULED, WarrantyCase::COMPLETED])->select('subcontractor_id'))
            ->orderBy('business_name')->orderBy('id')->get(['id', 'business_name']);
    }

    #[Computed]
    public function commitments(): CrewBookings
    {
        return CrewBookings::during($this->location ?? abort(403), $this->firstDay->toDateString(), $this->lastDay->toDateString());
    }

    /**
     * The work with confirmed dates in the weeks shown, the earliest first.
     *
     * @return Collection<int, WorkPackage>
     */
    #[Computed]
    public function booked(): Collection
    {
        $query = WorkPackage::query()
            ->whereNotNull('scheduled_first_day')
            ->where('scheduled_first_day', '<=', $this->lastDay->endOfDay())
            ->where('scheduled_last_day', '>=', $this->firstDay->toDateString())
            ->whereIn('project_id', $this->jobs()
                ->when($this->mine, fn (Builder $jobs) => $jobs->where('production_manager_id', Auth::id()))->select('id'))
            ->when($this->crewId !== null, fn (Builder $work) => $work
                ->whereHas('currentAward', fn (Builder $award) => $award->where('subcontractor_id', $this->crewId)));

        match ($this->status) {
            'waiting' => $query->whereNull('work_started_on'),
            'active' => $query->whereNotNull('work_started_on')->whereNull('work_finished_on'),
            'finished' => $query->whereNotNull('work_finished_on'),
            'unassigned' => $query->whereDoesntHave('currentAward'),
            'overdue' => $query->whereNull('work_finished_on')->where('scheduled_last_day', '<', RoughTimeframe::today($this->location)->toDateString()),
            default => null,
        };

        if ($this->show === 'day') {
            $query->with(['project.property', 'latestDailyUpdate'])
                ->withCount(['dailyUpdates as open_blockers_count' => fn ($updates) => $updates->openBlockers()]);
        }

        return $query->with(['project.account', 'project.location', 'project.handoff', 'project.workPackages', 'currentAward.subcontractor'])
            ->orderBy('scheduled_first_day')
            ->orderBy('project_id')
            ->orderBy('position')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * Warranty visits in the weeks shown, the earliest first (slice 22, step
     * 22b; decision 177, question 6).
     *
     * @return Collection<int, WarrantyCase>
     */
    #[Computed]
    public function warrantyVisits(): Collection
    {
        if (in_array($this->status, ['active', 'unassigned', 'overdue'], true)) {
            return new Collection;
        }

        return WarrantyCase::query()
            ->whereIn('state', match ($this->status) {
                'waiting' => [WarrantyCase::SCHEDULED],
                'finished' => [WarrantyCase::COMPLETED],
                default => [WarrantyCase::SCHEDULED, WarrantyCase::COMPLETED],
            })
            ->whereBetween('visit_on', [$this->firstDay->toDateString(), $this->lastDay->endOfDay()])
            ->whereIn('project_id', $this->jobs()->select('id'))
            ->when($this->mine, fn (Builder $visits) => $visits->where('owner_id', Auth::id()))
            ->when($this->crewId !== null, fn (Builder $visits) => $visits->where('subcontractor_id', $this->crewId))
            ->with(['project', 'subcontractor'])
            ->orderBy('visit_on')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * Ready to schedule, with no confirmed dates, and a rough start less than
     * three weeks away: the soonest first.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function needsDatesSoon(): Collection
    {
        if ($this->location === null) {
            return new Collection;
        }

        $jobs = $this->jobs()->where('production_state', ProjectProductionState::PreProduction)
            ->when($this->mine, fn (Builder $jobs) => $jobs->where('production_manager_id', Auth::id()));
        $ready = $this->allUnscheduled
            ? Readiness::whereReady($jobs)
            : NeedsDatesSoon::where($jobs, $this->location);

        return $ready
            ->with(['account', 'location'])
            ->orderBy('timeframe_earliest')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();
    }

    public function updatedLocationId(): void
    {
        $this->crewId = null;
        unset($this->location, $this->thisWeek, $this->selectedDay, $this->firstDay, $this->lastDay, $this->booked, $this->needsDatesSoon);
    }

    /**
     * Move the weeks shown on or back by six, or back to this week.
     */
    public function move(int $weeks): void
    {
        $step = $weeks <=> 0;
        $this->from = $step === 0 ? '' : match ($this->show) {
            'day' => $this->selectedDay->addDays($step)->toDateString(),
            'week' => $this->selectedDay->addWeeks($step)->toDateString(),
            'month' => $this->selectedDay->addMonthsNoOverflow($step)->toDateString(),
            default => $this->firstDay->addWeeks(self::WEEKS * $step)->toDateString(),
        };

        unset($this->selectedDay, $this->firstDay, $this->lastDay, $this->booked);
    }

    public function selectDay(string $date): void
    {
        $this->show = 'day';
        $this->from = $date;
    }

    public function today(): void
    {
        $this->selectDay('');
        $this->mine = true;
        $this->status = '';
        $this->crewId = null;
    }
}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-5 wrap-anywhere" data-test="production-schedule">
    @php
        $location = $this->location;
        $first = $this->firstDay;
        $last = $this->lastDay;
        $today = RoughTimeframe::today($location);
        $booked = $this->booked;
        $views = ['list' => __('6 weeks'), 'day' => __('Day'), 'week' => __('Week'), 'month' => __('Month')];
        $statuses = ['waiting' => __('Not started'), 'active' => __('In progress'), 'finished' => __('Finished'), 'unassigned' => __('Needs a crew'), 'overdue' => __('Running over')];
        $view = isset($views[$show]) ? $show : 'list';
        $queue = array_filter(['queue' => 'schedule', 'queue_location' => $location?->id, 'queue_week' => $first->toDateString(),
            'queue_view' => $view === 'list' ? null : $view, 'queue_status' => $status, 'queue_crew' => $crewId, 'queue_mine' => $mine ? '1' : null]);
        $jobLink = fn (WorkPackage $item, array $parameters = []): string => route('customers.journey', [
            'account' => $item->project->account_id, 'project' => $item->project_id, 'stage' => 'production', ...$queue, ...$parameters,
        ]);
        $canMove = fn (WorkPackage $item): bool => ! $item->hasStarted() && Auth::user()->can('managePreProduction', $item->project)
            && Readiness::for($item->project)->isReadyToSchedule();
    @endphp

    <header class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="font-nav text-2xl font-bold tracking-tight text-ink sm:text-3xl">{{ __('Schedule') }}</h1>
            <flux:subheading data-test="schedule-scope">
                {{ $location === null ? __('Work booked with customers.') : ($view === 'list' ? __('Work booked at :location, week by week. Dates are confirmed and changed on each job.', ['location' => $location->name]) : $location->name) }}
            </flux:subheading>
        </div>
        @if ($location !== null)
            <div class="flex flex-wrap gap-2">
                @if (Auth::user()->hasPermissionAt(Permission::SalesAccess, $location))
                    <flux:button :href="route('sales.calendar', ['location' => $location->id, 'view' => $view, 'date' => $first->toDateString(), 'month' => $first->format('Y-m')])" wire:navigate>{{ __('Sales calendar') }}</flux:button>
                @endif
                <flux:button variant="primary" icon="calendar-days" wire:click="today" data-test="my-jobs-today">{{ __('My jobs today') }}</flux:button>
            </div>
        @endif
    </header>

    @if ($location === null)
        <div class="rounded-xl border border-zinc-200 bg-card p-5" data-test="schedule-none">
            <flux:text>{{ __('There are no projects for you to see.') }}</flux:text>
        </div>
    @else
        <div class="production-tabs grid-cols-4" role="group" aria-label="{{ __('Schedule view') }}">
            @foreach ($views as $key => $label)
                <button type="button" wire:key="schedule-view-{{ $key }}" aria-pressed="{{ $view === $key ? 'true' : 'false' }}" wire:click="$set('show', '{{ $key }}')" data-test="schedule-view-{{ $key }}">{{ $label }}</button>
            @endforeach
        </div>

        <details wire:key="dispatch-filters-{{ $view }}" @if ($view !== 'day') open @endif>
            <summary class="cursor-pointer py-2 text-sm font-medium text-wall-teal">
                {{ __('Filters') }} · {{ $mine ? __('Assigned to me') : __('All assignments') }}
                @if ($crewId) · {{ $this->crews->firstWhere('id', $crewId)?->business_name ?? __('Unknown crew') }} @endif
                @if (isset($statuses[$status])) · {{ $statuses[$status] }} @endif
            </summary>
        <div class="mt-1 grid items-end gap-3 sm:grid-cols-2 xl:flex xl:flex-wrap">
            @if ($this->locations->count() > 1)
                <flux:select wire:model.live="locationId" :label="__('Location')" class="xl:max-w-48" data-test="schedule-location">
                    @foreach ($this->locations as $option)
                        <flux:select.option :value="$option->id" wire:key="schedule-location-{{ $option->id }}">{{ $option->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:select wire:model.live="crewId" :label="__('Crew')" class="xl:max-w-56" wire:key="schedule-crews-{{ $location->id }}">
                <flux:select.option value="">{{ __('All crews') }}</flux:select.option>
                @foreach ($this->crews as $crew)
                    <flux:select.option :value="$crew->id" wire:key="schedule-crew-{{ $crew->id }}">{{ $crew->business_name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="status" :label="__('Booking status')" class="xl:max-w-48">
                <flux:select.option value="">{{ __('All bookings') }}</flux:select.option>
                @foreach ($statuses as $key => $label)
                    <flux:select.option :value="$key" wire:key="schedule-status-{{ $key }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input type="date" wire:model.live="from" :label="__('Go to date')" class="xl:max-w-48" />
            <div class="flex min-h-10 items-center"><flux:checkbox wire:model.live="mine" :label="__('Assigned to me')" /></div>
        </div>
        </details>

        {{-- Ready jobs whose rough start is close and that have no dates yet (decision 144, question 8). --}}
        @if ($view === 'list')
        <div class="production-card flex flex-col gap-3" data-test="schedule-needs-dates">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 class="production-title">{{ $allUnscheduled ? __('Ready to schedule') : __('Needs dates soon') }} ({{ $this->needsDatesSoon->count() }})</h2>
                    <flux:subheading>{{ $allUnscheduled ? __('Ready jobs with at least one date still to confirm.') : __('Ready jobs expected to start in less than :weeks weeks with dates still to confirm.', ['weeks' => NeedsDatesSoon::WEEKS]) }}</flux:subheading>
                </div>
                <flux:button size="sm" wire:click="$toggle('allUnscheduled')">{{ $allUnscheduled ? __('Due soon') : __('All unscheduled jobs') }}</flux:button>
            </div>

            @if ($this->needsDatesSoon->isEmpty())
                <flux:text data-test="schedule-needs-dates-none">{{ $allUnscheduled ? __('No ready jobs are waiting for dates.') : __('No ready job needs its dates soon.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->needsDatesSoon as $project)
                        <li wire:key="schedule-soon-{{ $project->id }}" class="flex flex-col py-3 first:pt-0 last:pb-0" data-test="schedule-needs-dates-project">
                            <a href="{{ route('customers.journey', ['account' => $project->account_id, 'project' => $project->id, 'stage' => 'production', ...$queue]).'#project-step-work' }}" wire:navigate class="font-semibold text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink">{{ $project->title }} · {{ __('Set dates') }}</a>
                            <span class="text-sm text-zinc-700">{{ $project->account->display_name }} &middot; {{ $project->production_manager_name ?? __('No Production Manager') }}</span>
                            <span class="text-sm text-zinc-700">
                                @if ($project->timeframe_earliest->lt(NeedsDatesSoon::cutoff($location)))
                                    <flux:badge size="sm" color="amber" class="me-1">{{ __('Needs dates soon') }}</flux:badge>
                                @endif
                                {{ __('Rough timeframe: :when', ['when' => RoughTimeframe::of($project)]) }}
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
        @endif

        <div class="flex flex-wrap items-center justify-between gap-3">
            <flux:heading size="lg" level="2" data-test="schedule-range">
                {{ match ($view) {
                    'month' => $first->format('F Y'),
                    'day' => $first->format('l, M j, Y'),
                    default => __(':from to :to', ['from' => $first->format($first->year === $last->year ? 'M j' : 'M j, Y'), 'to' => $last->format('M j, Y')]),
                } }}
            </flux:heading>

            <div class="flex flex-wrap gap-2">
                <flux:button size="sm" icon="chevron-left" wire:click="move(-1)" data-test="schedule-earlier">{{ __('Earlier') }}</flux:button>
                @unless ($today->between($first, $last) && ($view !== 'list' || $first->equalTo($this->thisWeek)))
                    <flux:button size="sm" wire:click="move(0)" data-test="schedule-this-week">{{ $view === 'list' ? __('This week') : __('Today') }}</flux:button>
                @endunless
                <flux:button size="sm" icon-trailing="chevron-right" wire:click="move(1)" data-test="schedule-later">{{ __('Later') }}</flux:button>
            </div>
        </div>

        @if ($booked->count() >= $this::LIMIT || $this->warrantyVisits->count() >= $this::LIMIT || ($view === 'list' && $this->needsDatesSoon->count() >= $this::LIMIT))
            <flux:callout icon="information-circle" data-test="schedule-limit">
                <flux:callout.text>{{ __('Each list shows up to :count records. Narrow the dates or filter by crew to check bookings.', ['count' => $this::LIMIT]) }}</flux:callout.text>
            </flux:callout>
        @endif

        @if ($view === 'week' || $view === 'month')
            @php
                $start = $first->startOfWeek(CarbonImmutable::MONDAY);
                $end = $last->endOfWeek(CarbonImmutable::SUNDAY);
                $movable = $booked->filter($canMove)->modelKeys();
            @endphp
            <p class="text-sm text-zinc-600">
                {{ __('Select a date for field details. Crew overlaps include other accepted windows and scheduled warranty visits here.') }}
                @if ($movable !== [])
                    {{ __('Drag a booking to a date or choose Reschedule to review the change before saving.') }}
                @endif
            </p>
            <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-card shadow-sm focus-visible:outline-2 focus-visible:outline-wall-teal"
                role="region" tabindex="0" aria-label="{{ __('Production bookings') }}" x-data="{ moving: null, over: null }">
                <div @class(['grid text-sm', 'min-w-[52rem] grid-cols-7' => $view === 'month', 'sm:grid-cols-2 xl:grid-cols-7' => $view === 'week'])>
                    @for ($day = $start; $day->lte($end); $day = $day->addDay())
                        @if (! $day->between($first, $last))
                            <div wire:key="outside-{{ $day->toDateString() }}" class="border-e border-b border-zinc-200 bg-ink/[0.025]"></div>
                            @continue
                        @endif
                        @php
                            $work = $booked->filter(fn (WorkPackage $item): bool => $day->between($item->scheduled_first_day, $item->scheduled_last_day));
                            $visits = $this->warrantyVisits->filter(fn (WarrantyCase $case): bool => $case->visit_on?->isSameDay($day) ?? false);
                        @endphp
                        <div wire:key="dispatch-{{ $day->toDateString() }}" class="flex min-h-28 min-w-0 flex-col gap-2 border-e border-b border-zinc-200 p-2"
                            data-day="{{ $day->toDateString() }}"
                            @if ($day->gte($today))
                                x-on:dragover.prevent="if (moving) over = $el.dataset.day"
                                x-bind:class="over === $el.dataset.day && 'bg-banana/20'"
                                x-on:drop.prevent="if (moving) { const target = new URL(moving); target.searchParams.set('new_start', $el.dataset.day); moving = over = null; window.location.assign(target) }"
                            @endif>
                            <button type="button" wire:click="selectDay('{{ $day->toDateString() }}')"
                                class="flex min-h-9 cursor-pointer items-center justify-between gap-2 rounded-lg px-2 font-nav text-xs font-semibold tabular-nums hover:bg-banana/30 {{ $day->isSameDay($today) ? 'bg-banana text-ink' : 'text-wall-teal' }}">
                                <span>{{ $day->format('D j') }}</span><span>{{ $work->count() + $visits->count() }}</span>
                            </button>
                            @foreach ($work as $item)
                                @php
                                    $award = $item->currentAward;
                                    $isMovable = in_array($item->id, $movable, true);
                                    $overlap = ! $item->hasFinished() && $this->commitments->overlaps($award?->subcontractor_id, 'package-'.$item->id, $day, $day);
                                    $reschedule = $jobLink($item, ['reschedule_package' => $item->id]).'#work-schedule-'.$item->id;
                                @endphp
                                <div wire:key="dispatch-{{ $day->toDateString() }}-{{ $item->id }}"
                                    @class(['rounded-lg border-s-3 p-2 text-xs', 'cursor-grab select-none active:cursor-grabbing' => $isMovable,
                                        'border-zinc-300 bg-zinc-100' => $item->hasFinished(),
                                        'border-amber-400 bg-amber-50' => ! $item->hasFinished() && ($overlap || ! $award),
                                        'border-wall-teal bg-teal-50' => ! $item->hasFinished() && ! $overlap && $award])
                                    @if ($isMovable)
                                        draggable="true" data-move="{{ $reschedule }}"
                                        x-on:dragstart="moving = $el.dataset.move; $event.dataTransfer.clearData(); $event.dataTransfer.setData('text/plain', '{{ $item->id }}')"
                                        x-on:dragend="moving = over = null"
                                    @endif>
                                    {{-- wire:navigate cancels mousedown, preventing a drag from starting on the job text. --}}
                                    <a href="{{ $jobLink($item).'#work-package-'.$item->id }}"
                                        @if ($isMovable) draggable="true" @else draggable="false" wire:navigate @endif
                                        @class(['block hover:underline', 'cursor-grab active:cursor-grabbing' => $isMovable])>
                                        <strong class="block">{{ $item->project->customerAndJobNumber() }}</strong>
                                        <span class="block">{{ $item->name }}</span>
                                        <span class="mt-1 block font-medium">{{ $award?->subcontractor->business_name ?? __('Needs a crew') }}</span>
                                        @if ($item->hasFinished())
                                            <span>{{ __('Finished') }}</span>
                                        @elseif ($overlap)
                                            <strong class="text-amber-900">{{ __('Crew overlap') }}</strong>
                                        @elseif ($item->hasStarted())
                                            <span>{{ __('In progress') }}</span>
                                        @endif
                                    </a>
                                    @if ($isMovable)
                                        <div class="mt-1 flex flex-wrap items-center justify-between gap-1">
                                            <a draggable="false" href="{{ $reschedule }}" class="inline-flex min-h-9 items-center font-medium text-wall-teal underline" wire:navigate>{{ __('Reschedule') }}</a>
                                            <span class="grid size-9 place-content-center grid-cols-[repeat(2,3px)] gap-[3px] rounded-md bg-ink/5 text-zinc-600 hover:bg-ink/10"
                                                title="{{ __('Drag to reschedule') }}" aria-hidden="true">
                                                @for ($dot = 0; $dot < 6; $dot++)
                                                    <span class="size-[3px] rounded-full bg-current"></span>
                                                @endfor
                                            </span>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                            @foreach ($visits as $visit)
                                <a wire:key="dispatch-warranty-{{ $visit->id }}" href="{{ route('projects.warranty-case', ['project' => $visit->project, 'warrantyCase' => $visit, ...$queue]) }}" wire:navigate class="rounded-lg border-s-3 border-sky-400 bg-sky-50 p-2 text-xs hover:underline">
                                    <strong class="block">{{ __('Warranty visit') }}</strong>{{ $visit->project->title }} · {{ $visit->doneByWords() }}
                                    @if ($visit->state === WarrantyCase::COMPLETED)
                                        <span>{{ __('Completed') }}</span>
                                    @elseif ($this->commitments->overlaps($visit->subcontractor_id, 'warranty-'.$visit->id, $day, $day))
                                        <strong class="block text-amber-900">{{ __('Crew overlap') }}</strong>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    @endfor
                </div>
            </div>
        @else
        <div @class(['grid items-start gap-4', 'lg:grid-cols-2' => $view === 'list'])>
        @foreach (range(0, $view === 'day' ? 0 : $this::WEEKS - 1) as $offset)
            @php
                $monday = $first->addWeeks($offset);
                $sunday = $view === 'day' ? $monday : $monday->addDays(6);
                $inWeek = $booked->filter(fn (WorkPackage $package): bool => $package->scheduled_first_day->lessThanOrEqualTo($sunday) && $package->scheduled_last_day->greaterThanOrEqualTo($monday));
                $visits = $this->warrantyVisits->filter(fn (WarrantyCase $case): bool => $case->visit_on !== null && $case->visit_on->between($monday, $sunday));
            @endphp

            <div wire:key="schedule-week-{{ $monday->toDateString() }}" class="production-card flex flex-col gap-3" data-test="schedule-week">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <flux:heading size="lg" level="3">
                        {{ $view === 'day' ? __('Field work') : __('Week of :day', ['day' => $monday->format('D, M j')]) }}
                        @if ($view === 'list' && $monday->equalTo($this->thisWeek))
                            <flux:badge size="sm" color="sky" class="ms-1">{{ __('This week') }}</flux:badge>
                        @endif
                    </flux:heading>
                    <span class="text-sm text-zinc-500">{{ trans_choice(':count booking|:count bookings', $inWeek->count() + $visits->count()) }}</span>
                </div>

                @if ($inWeek->isEmpty() && $visits->isEmpty())
                    <flux:text class="text-sm" data-test="schedule-week-empty">{{ __('Nothing booked.') }}</flux:text>
                @else
                    <ul class="flex flex-col divide-y divide-zinc-200">
                        @foreach ($inWeek as $package)
                            @php
                                $project = $package->project;
                                $crew = $package->currentAward;
                                $overlap = ! $package->hasFinished() && $this->commitments->overlaps($crew?->subcontractor_id, 'package-'.$package->id,
                                    $package->scheduled_first_day->max($monday), $package->scheduled_last_day->min($sunday));
                            @endphp

                            <li wire:key="schedule-{{ $monday->toDateString() }}-{{ $package->id }}" class="flex flex-col gap-1 py-4 first:pt-0 last:pb-0" data-test="schedule-booking">
                                <span class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-ink" data-test="schedule-booking-days">{{ WorkPackageWindow::describe($package->scheduled_first_day, $package->scheduled_last_day) }}</span>
                                    {{-- The work in progress (slice 14, step 14a). --}}
                                    @if ($package->hasFinished())
                                        <flux:badge size="sm" color="emerald">{{ __('Finished') }}</flux:badge>
                                    @elseif ($package->hasStarted())
                                        <flux:badge size="sm" color="sky">{{ __('In progress') }}</flux:badge>
                                    @endif
                                    @if ($overlap)
                                        <flux:badge size="sm" color="amber" data-test="crew-overlap">{{ __('Crew overlap') }}</flux:badge>
                                    @endif
                                    @if ($package->isRunningOver($today))
                                        <flux:badge size="sm" color="rose" data-test="schedule-running-over">{{ __('Running over') }}</flux:badge>
                                    @endif
                                </span>
                                <a href="{{ $jobLink($package).'#work-package-'.$package->id }}" wire:navigate class="font-semibold text-wall-teal hover:underline">{{ $project->title }} · {{ __('View booking') }}</a>
                                <span class="text-sm text-zinc-700">
                                    {{ $project->workPackages->count() > 1 ? $package->name.' · ' : '' }}{{ trans_choice(':count working day|:count working days', WorkPackageWindow::workingDaysBetween($package->scheduled_first_day, $package->scheduled_last_day)) }} &middot; {{ trans_choice('smallest crew: :count person|smallest crew: :count people', $package->minimum_crew) }}
                                </span>
                                {{-- Who does it (slice 13, step 13b). --}}
                                <span class="text-sm text-ink" data-test="schedule-booking-crew">{{ $package->currentAward === null ? __('Not given to a subcontractor yet') : __('Crew: :name', ['name' => $package->currentAward->subcontractor->business_name]) }}</span>
                                <span class="text-sm text-zinc-500">
                                    {{ $project->customerAndJobNumber() }} &middot; {{ $project->production_manager_id === Auth::id() ? __('Yours') : ($project->production_manager_name ?? __('No Production Manager')) }} &middot; {{ __('Colors: :state', ['state' => mb_strtolower(__($project->color_readiness->label()))]) }}
                                </span>
                                @if ($overlap)
                                    <p class="text-sm text-amber-900">{{ __('Check capacity with the crew. Another accepted window, booking or warranty visit overlaps here.') }}</p>
                                @endif
                                @if ($view === 'day')
                                    @include('partials.schedule-field')
                                @else
                                    <div class="mt-1 flex flex-wrap gap-2">
                                        <flux:button size="sm" wire:click="selectDay('{{ ($package->scheduled_first_day->max($monday))->toDateString() }}')">{{ __('Open day') }}</flux:button>
                                        @if ($canMove($package))
                                            <flux:button size="sm" :href="$jobLink($package, ['reschedule_package' => $package->id]).'#work-schedule-'.$package->id" wire:navigate>{{ __('Reschedule') }}</flux:button>
                                        @endif
                                    </div>
                                @endif
                            </li>
                        @endforeach

                        {{-- Warranty visits (slice 22, step 22b). --}}
                        @foreach ($visits as $case)
                            <li wire:key="schedule-{{ $monday->toDateString() }}-warranty-{{ $case->id }}" class="flex flex-col py-3 first:pt-0 last:pb-0" data-test="schedule-warranty-visit">
                                <span class="flex flex-wrap items-center gap-2">
                                    <span class="font-semibold text-ink">{{ $case->visit_on->format('D, M j') }}</span>
                                    <flux:badge size="sm" color="amber">{{ __('Warranty visit') }}</flux:badge>
                                    @if ($case->state === WarrantyCase::COMPLETED)
                                        <flux:badge size="sm" color="emerald">{{ __('Completed') }}</flux:badge>
                                    @elseif ($this->commitments->overlaps($case->subcontractor_id, 'warranty-'.$case->id, $case->visit_on, $case->visit_on))
                                        <flux:badge size="sm" color="amber">{{ __('Crew overlap') }}</flux:badge>
                                    @endif
                                </span>
                                <a href="{{ route('projects.warranty-case', ['project' => $case->project, 'warrantyCase' => $case, ...$queue]) }}" wire:navigate class="text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink">{{ $case->project->title }} · {{ __('View warranty visit') }}</a>
                                <span class="text-sm text-zinc-700">{{ $case->summary() }}</span>
                                <span class="text-sm text-ink">{{ __('Done by :who', ['who' => $case->doneByWords()]) }}</span>
                                <span class="text-sm text-zinc-500">{{ $case->owner_id === Auth::id() ? __('Yours') : ($case->owner_name ?? __('Nobody owns it yet')) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endforeach
        </div>
        @endif
    @endif
</section>
