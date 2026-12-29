<?php

use App\Actions\Appointments\ReleaseCancelledLead;
use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProposalResult;
use App\Models\Appointment;
use App\Models\ContactCenterSettings;
use App\Models\Lead;
use App\Models\Location;
use App\Support\Proposals\ProposalValidity;
use App\Support\Sales\AppointmentDays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Sales > Calendar (docs/slice-6-appointments-plan.md, steps 6a and 6b): a
 * plain list of the appointments still to come, and under it the Leads whose
 * appointment was cancelled and that still wait to be booked again, and the
 * pending bids with how long each has left (slice 9, step 9a). Beside the
 * list, a month to look at (slice 43, step 43a): each day with its
 * appointments, those already run too. It shows no free time.
 *
 * A manager sees every appointment at the Locations where they manage
 * appointments. Anyone else sees only their own, and only at a Location where
 * they may still see Leads. Location stays the boundary.
 */
return new #[Title('Calendar')] class extends Component {
    /** The most appointments listed. More than this is said, not hidden. */
    public const int LIMIT = 200;

    /** List is upcoming only. The calendar also shows visits that were held. */
    #[Url(as: 'view')]
    public string $show = 'list';

    /** The month shown, as "2026-11", defaulting to the selected day’s month. */
    #[Url]
    public string $month = '';

    #[Url]
    public string $date = '';

    #[Url(as: 'location')]
    public ?int $locationId = null;

    #[Url(as: 'estimator')]
    public ?int $estimatorId = null;

    public function mount(): void
    {
        $this->authorize(Permission::SalesAccess);
    }

    public function hydrate(): void
    {
        $this->authorize(Permission::SalesAccess);
    }

    /** @return Collection<int, Location> */
    #[Computed]
    public function locations(): Collection
    {
        $user = Auth::user();

        return $user->locationsWhere(Permission::ViewLeads)
            ->merge($user->locationsWhere(Permission::ManageAppointments))
            ->sortBy('name')->values();
    }

    public function updatedLocationId(): void
    {
        $this->estimatorId = null;
    }

    /** @return Collection<int, string> */
    #[Computed]
    public function estimators(): Collection
    {
        return AppointmentDays::calendar(Auth::user(), $this->locationId)
            ->whereNotNull('salesperson_id')
            ->selectRaw('salesperson_id, max(salesperson_name) as name')
            ->groupBy('salesperson_id')
            ->orderBy('name')
            ->pluck('name', 'salesperson_id');
    }

    #[Computed]
    public function focusDay(): CarbonImmutable
    {
        $zone = (string) config('app.display_timezone');
        if (preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/D', $this->date)) {
            $day = CarbonImmutable::createFromFormat('!Y-m-d', $this->date, $zone);
            if ($day && $day->toDateString() === $this->date) {
                return $day;
            }
        }

        return CarbonImmutable::now($zone)->startOfDay();
    }

    public function selectDay(string $date): void
    {
        $this->date = $date;
        unset($this->focusDay);
        $this->date = $this->focusDay->toDateString();
        $this->month = $this->focusDay->format('Y-m');
        $this->show = 'day';
    }

    public function shiftDate(int $direction): void
    {
        $step = $this->show === 'week' ? 7 : 1;
        $this->date = $direction === 0 ? '' : $this->focusDay->addDays($direction < 0 ? -$step : $step)->toDateString();
        $this->updatedDate();
    }

    public function updatedDate(): void
    {
        unset($this->focusDay);
        $this->month = $this->focusDay->format('Y-m');
    }

    /**
     * The first day of the month shown, in the company's time.
     */
    #[Computed]
    public function monthStart(): CarbonImmutable
    {
        $zone = (string) config('app.display_timezone');
        $typed = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) === 1 ? CarbonImmutable::createFromFormat('!Y-m', $this->month, $zone) : null;

        return $typed ?: $this->focusDay->startOfMonth();
    }

    public function shiftMonth(int $by): void
    {
        $this->month = ($by < 0 ? $this->monthStart->subMonth() : $this->monthStart->addMonth())->format('Y-m');
        unset($this->monthStart, $this->monthDays);
        $this->date = $this->monthStart->toDateString();
    }

    public function thisMonth(): void
    {
        $this->month = $this->date = '';
        unset($this->focusDay, $this->monthStart, $this->monthDays);
    }

    /**
     * The month's appointments that stand or were held, by their day in
     * their own Location's time, earliest first: booked, run and no-show.
     * The same people's as the list.
     *
     * @return Collection<string, Collection<int, Appointment>>
     */
    #[Computed]
    public function monthDays(): Collection
    {
        $start = $this->monthStart;

        return $this->visitsBetween($start, $start->addMonth());
    }

    /** @return Collection<string, Collection<int, Appointment>> */
    private function visitsBetween(CarbonImmutable $start, CarbonImmutable $until): Collection
    {
        $appointments = $this->filteredAppointments()
            // A day wider each side: a Location's own day can start before or after the company's.
            ->whereBetween('starts_at', [$start->subDay()->utc(), $until->addDay()->utc()])
            ->with(['account', 'property', 'location', 'lead.account' => fn ($accounts) => $accounts->visibleTo(Auth::user())])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        return AppointmentDays::group($appointments)
            ->filter(fn (Collection $day, string $date): bool => $date >= $start->toDateString() && $date < $until->toDateString())
            ->sortKeys();
    }

    /** @return Builder<Appointment> */
    private function filteredAppointments(): Builder
    {
        return AppointmentDays::calendar(Auth::user(), $this->locationId)
            ->when($this->estimatorId !== null, fn (Builder $query) => $query->where('salesperson_id', $this->estimatorId));
    }

    #[Computed]
    public function total(): int
    {
        return $this->filteredAppointments()->upcomingAt(now())->count();
    }

    /**
     * The appointments, soonest first, grouped by their day in their own
     * Location's time.
     *
     * @return Collection<string, Collection<int, Appointment>>
     */
    #[Computed]
    public function days(): Collection
    {
        if (in_array($this->show, ['day', 'week'], true)) {
            $week = $this->show === 'week';
            $start = $week ? $this->focusDay->startOfWeek(CarbonImmutable::SUNDAY) : $this->focusDay;

            return $this->visitsBetween($start, $start->addDays($week ? 7 : 1));
        }

        $appointments = $this->filteredAppointments()->upcomingAt(now())
            ->with(['account', 'property', 'location', 'lead.account' => fn ($accounts) => $accounts->visibleTo(Auth::user())])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        return AppointmentDays::group($appointments, longDate: true);
    }

    /**
     * The cancelled appointments of Leads that are still with their
     * salesperson and not yet booked again (rulebook, rule 8), longest-waiting
     * first. A manager sees every one at the Locations they manage; anyone
     * else sees the Leads that are theirs.
     *
     * @return Collection<int, Appointment>
     */
    #[Computed]
    public function toRebook(): Collection
    {
        $user = Auth::user();
        $managed = $user->locationsWhere(Permission::ManageAppointments)->modelKeys();
        $viewable = $user->locationsWhere(Permission::ViewLeads)->modelKeys();

        return Appointment::query()
            ->whereIn('state', [AppointmentState::Cancelled, AppointmentState::NoShow])
            // Only the Lead's latest appointment: an earlier cancellation that was already booked again is history.
            ->whereIn('id', Appointment::query()->selectRaw('max(id)')->groupBy('lead_id'))
            ->whereHas('lead', function (Builder $lead) use ($user, $managed, $viewable): void {
                $lead->where('status', LeadStatus::AppointmentCancelled)->where(function (Builder $visible) use ($user, $managed, $viewable): void {
                    $visible
                        ->whereIn('location_id', $managed)
                        ->orWhere(fn (Builder $own) => $own->where('assigned_user_id', $user->id)->whereIn('location_id', $viewable));
                });
            })
            ->with(['account', 'property', 'location', 'lead'])
            ->orderBy('state_changed_at')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * Appointments whose time has come and that nobody has yet marked run or
     * no-show, oldest first (decision 125). An appointment stays operationally
     * incomplete until it has that answer (product-architecture.md, 5.6). Only
     * those whose Lead is still booked with Sales: the rest can no longer be
     * answered.
     *
     * @return Collection<int, Appointment>
     */
    #[Computed]
    public function toCloseOut(): Collection
    {
        $user = Auth::user();
        $managed = $user->locationsWhere(Permission::ManageAppointments)->modelKeys();
        $viewable = $user->locationsWhere(Permission::ViewLeads)->modelKeys();

        return Appointment::query()
            ->awaitingCloseOutAt(now())
            ->whereHas('lead', fn (Builder $lead) => $lead->where('status', LeadStatus::AppointmentBooked))
            ->where(function (Builder $visible) use ($user, $managed, $viewable): void {
                $visible
                    ->whereIn('location_id', $managed)
                    ->orWhere(fn (Builder $own) => $own->where('salesperson_id', $user->id)->whereIn('location_id', $viewable));
            })
            ->with(['account', 'property', 'location'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit(self::LIMIT + 1)
            ->get();
    }

    /**
     * How many days a cancelled Lead stays with its salesperson before it is
     * released to the Contact Center (decisions 116 and 119).
     */
    #[Computed]
    public function releaseDays(): int
    {
        return ContactCenterSettings::current()->cancelled_release_days;
    }

    /**
     * Leads the timer released to the Contact Center that can still be taken
     * back by the salesperson they were released from (rulebook, rule 12),
     * most recently released first. A salesperson sees their own; a manager
     * sees every one at the Locations they manage.
     *
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function released(): Collection
    {
        $user = Auth::user();
        $managed = $user->locationsWhere(Permission::ManageAppointments)->modelKeys();
        $viewable = $user->locationsWhere(Permission::ViewLeads)->modelKeys();

        return Lead::query()
            ->where('status', LeadStatus::Qualified)
            ->whereNotNull('released_from_user_id')
            ->where(function (Builder $visible) use ($user, $managed, $viewable): void {
                $visible
                    ->whereIn('location_id', $managed)
                    ->orWhere(fn (Builder $own) => $own->where('released_from_user_id', $user->id)->whereIn('location_id', $viewable));
            })
            ->with(['account', 'property', 'location', 'releasedFrom'])
            ->orderByDesc('released_from_sales_at')
            ->orderByDesc('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * Leads still with their salesperson after an appointment that was run,
     * with a proposal pending, soonest to expire first
     * (docs/slice-9-pending-rehash-plan.md, step 9a). A Lead leaves its
     * salesperson when the last of its pending proposals has expired, so each
     * is placed by that day. A manager sees every one at the Locations they
     * manage; anyone else sees the Leads that are theirs.
     *
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function pendingBids(): Collection
    {
        $user = Auth::user();
        $managed = $user->locationsWhere(Permission::ManageAppointments)->modelKeys();
        $viewable = $user->locationsWhere(Permission::ViewLeads)->modelKeys();
        $pending = fn ($proposals) => $proposals->counted()->where('result', ProposalResult::Pending);

        return Lead::query()
            ->where('status', LeadStatus::AppointmentRun)
            ->whereHas('proposals', $pending)
            ->where(function (Builder $visible) use ($user, $managed, $viewable): void {
                $visible
                    ->whereIn('location_id', $managed)
                    ->orWhere(fn (Builder $own) => $own->where('assigned_user_id', $user->id)->whereIn('location_id', $viewable));
            })
            ->with(['account', 'property', 'location', 'assignee', 'proposals' => $pending])
            ->withMax(['proposals as owned_until' => $pending], 'valid_until')
            ->orderBy('owned_until')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();
    }

    /**
     * Whether the person sees other people's appointments, so each row should
     * say whose it is.
     */
    #[Computed]
    public function seesOthers(): bool
    {
        return Auth::user()->locationsWhere(Permission::ManageAppointments)->isNotEmpty();
    }
}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-5 wrap-anywhere">
    @php
        $dated = in_array($show, ['day', 'week'], true);
        $focus = $this->focusDay;
        $weekStart = $focus->startOfWeek(CarbonImmutable::SUNDAY);
        $weekEnd = $weekStart->addDays(6);
        $views = ['list' => __('List'), 'day' => __('Day'), 'week' => __('Week'), 'month' => __('Month')];
        $calendarContext = array_filter([
            'queue' => 'sales-calendar',
            'queue_view' => isset($views[$show]) ? $show : 'list',
            'queue_date' => match ($show) {
                'month' => ($this->monthStart->isSameMonth($focus) ? $focus : $this->monthStart)->toDateString(),
                'day', 'week' => $focus->toDateString(),
                default => null,
            },
            'queue_location' => $locationId,
            'queue_estimator' => $estimatorId,
        ]);
        $visitUrl = fn (Appointment $appointment): string => $appointment->lead->account !== null
            && $appointment->account_id === $appointment->lead->account_id && $appointment->location_id === $appointment->lead->location_id
            ? route('customers.journey', ['account' => $appointment->account_id, 'lead' => $appointment->lead_id, 'stage' => 'appointment', 'appointment' => $appointment->id, ...$calendarContext])
            : route('leads.show', $appointment->lead_id);
    @endphp

    <header class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2" data-test="calendar-views">
            <h1 class="font-nav text-2xl font-bold tracking-tight text-ink sm:text-3xl">{{ __('Calendar') }}</h1>
            @can(Permission::ProductionAccess)
                <flux:button icon="calendar-days" :href="route('production.schedule', ['location' => $locationId, 'view' => $dated || $show === 'month' ? $show : null, 'from' => $show === 'month' ? $this->monthStart->toDateString() : $date])" wire:navigate>{{ __('Production schedule') }}</flux:button>
            @endcan
        </div>
        <div class="production-tabs grid-cols-4" role="group" aria-label="{{ __('Calendar view') }}">
            @foreach ($views as $key => $label)
                <button type="button" wire:key="calendar-view-{{ $key }}" aria-pressed="{{ ($show === $key || ($key === 'list' && !isset($views[$show]))) ? 'true' : 'false' }}" wire:click="$set('show', '{{ $key }}')" data-test="calendar-show-{{ $key }}">{{ $label }}</button>
            @endforeach
        </div>
        @if ($this->locations->count() > 1 || $this->seesOthers || $dated)
            <div class="flex flex-wrap items-end gap-3">
                @if ($this->locations->count() > 1)
                    <flux:select wire:model.live="locationId" :label="__('Visit location')" class="w-full sm:max-w-56">
                        <flux:select.option value="">{{ __('All my locations') }}</flux:select.option>
                        @foreach ($this->locations as $place)
                            <flux:select.option :value="$place->id" wire:key="visit-location-{{ $place->id }}">{{ $place->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
                @if ($this->seesOthers)
                    <flux:select wire:model.live="estimatorId" :label="__('Estimator')" class="w-full sm:max-w-56" wire:key="visit-estimator-{{ $locationId }}">
                        <flux:select.option value="">{{ __('All estimators') }}</flux:select.option>
                        @foreach ($this->estimators as $id => $name)
                            <flux:select.option :value="$id" wire:key="visit-estimator-option-{{ $id }}">{{ $name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
                @if ($dated)
                    <flux:input wire:model.live="date" type="date" :label="__('Go to date')" class="w-full sm:max-w-48" />
                @endif
            </div>
            @if ($estimatorId !== null || $locationId !== null)
                <flux:text size="sm">{{ __('Filters apply to the calendar. Closeout and follow-up lists still show all your work.') }}</flux:text>
            @endif
        @endif
        @if ($show === 'month')
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex items-center gap-1">
                    <flux:button icon="chevron-left" wire:click="shiftMonth(-1)" :aria-label="__('The month before')" data-test="calendar-month-before" />
                    <span aria-live="polite" class="min-w-36 text-center font-nav text-lg font-bold text-ink" data-test="calendar-month-name">{{ $this->monthStart->format('F Y') }}</span>
                    <flux:button icon="chevron-right" wire:click="shiftMonth(1)" :aria-label="__('The month after')" data-test="calendar-month-after" />
                </div>
                <flux:button size="sm" variant="ghost" wire:click="thisMonth" data-test="calendar-this-month">{{ __('This month') }}</flux:button>
            </div>
            <flux:subheading>{{ __('Each visit uses its location’s time. Choose a date to open that day.') }}</flux:subheading>
        @elseif ($dated)
            <div class="flex flex-wrap items-center gap-2">
                <flux:button icon="chevron-left" wire:click="shiftDate(-1)" :aria-label="$show === 'week' ? __('Previous week') : __('Previous day')" />
                <span aria-live="polite" class="min-w-36 text-center font-nav text-sm font-semibold tabular-nums sm:text-lg">
                    {{ $show === 'week' ? $weekStart->format($weekStart->year === $weekEnd->year ? 'M j' : 'M j, Y').' – '.$weekEnd->format('M j, Y') : $focus->format('D, M j, Y') }}
                </span>
                <flux:button icon="chevron-right" wire:click="shiftDate(1)" :aria-label="$show === 'week' ? __('Next week') : __('Next day')" />
                <flux:button variant="ghost" wire:click="shiftDate(0)">{{ __('Today') }}</flux:button>
            </div>
            <flux:subheading>{{ __('Times are local to each visit. Open a customer to review or reschedule the appointment.') }}</flux:subheading>
        @else
            <flux:subheading>
                {{ $this->seesOthers
                    ? __('Upcoming appointments at the locations you manage, soonest first. Each time is in its own location\'s time.')
                    : __('Your upcoming appointments, soonest first. Each time is in its own location\'s time.') }}
            </flux:subheading>
        @endif
    </header>

    @if ($this->toCloseOut->isNotEmpty())
        @php
            $oldest = $this->toCloseOut->first();
        @endphp
        <section class="rounded-xl border border-amber-300 bg-amber-50 p-4" data-test="calendar-to-close-out">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="min-w-0">
                    <flux:heading size="lg" level="2">{{ __('To close out') }} ({{ $this->toCloseOut->count() > self::LIMIT ? self::LIMIT.'+' : $this->toCloseOut->count() }})</flux:heading>
                    <flux:text size="sm">{{ __('Includes visits already in progress. Mark each as run or no-show, oldest first.') }}</flux:text>
                </div>
                <flux:button :href="route('leads.report', [$oldest->lead_id, $oldest->id])" wire:navigate data-test="calendar-first-closeout" class="max-w-full">
                    <span class="truncate">{{ __('Open :customer', ['customer' => $oldest->account->display_name]) }}</span>
                </flux:button>
            </div>
            <details class="mt-2" @if ($this->toCloseOut->count() === 1) open @endif>
                <summary class="cursor-pointer py-2 text-sm font-semibold text-wall-teal underline">{{ __('Visits awaiting closeout') }}</summary>
                <ul class="divide-y divide-amber-200">
                    @foreach ($this->toCloseOut->take(self::LIMIT) as $waiting)
                        @php
                            $startsAt = $waiting->starts_at->copy()->timezone($waiting->timezone);
                        @endphp

                        <li wire:key="calendar-close-out-{{ $waiting->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="calendar-close-out">
                            <div class="min-w-0 wrap-anywhere">
                                <div class="font-medium tabular-nums text-ink">{{ $startsAt->format('D, M j, Y') }} &middot; {{ $startsAt->format('g:i A T') }}</div>
                                <a href="{{ route('leads.show', $waiting->lead_id) }}" wire:navigate class="font-semibold text-wall-teal underline">
                                    {{ $waiting->account->display_name }}
                                </a>
                                <div class="text-sm text-zinc-700">{{ $waiting->property->summary() }}</div>
                            </div>

                            <div class="text-sm text-zinc-700 sm:text-right">
                                <div>{{ $waiting->location->name }}</div>
                                @if ($this->seesOthers)
                                    <div data-test="calendar-close-out-salesperson">{{ $waiting->salesperson_name }}</div>
                                @endif
                                <a href="{{ route('leads.report', [$waiting->lead_id, $waiting->id]) }}" wire:navigate class="font-semibold text-wall-teal underline" data-test="calendar-report-link">{{ __('After-action report') }}</a>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </details>
        </section>
    @endif

    @if ($show === 'month')
        @php
            $first = $this->monthStart;
            $cursor = $first->startOfWeek(\Carbon\CarbonInterface::SUNDAY);
            $last = $first->endOfMonth()->endOfWeek(\Carbon\CarbonInterface::SATURDAY);
            $today = \Carbon\CarbonImmutable::now((string) config('app.display_timezone'))->toDateString();
            $states = [AppointmentState::Run->value => __('ran'), AppointmentState::NoShow->value => __('no-show')];
        @endphp

        <div class="rounded-xl border border-zinc-200 bg-card text-sm" data-test="calendar-month" role="region" aria-label="{{ $first->format('F Y') }}">
            <div class="grid grid-cols-7">
                @foreach ([__('Sun'), __('Mon'), __('Tue'), __('Wed'), __('Thu'), __('Fri'), __('Sat')] as $weekday)
                    <div class="border-b border-zinc-200 py-1.5 text-center font-semibold text-zinc-600">{{ $weekday }}</div>
                @endforeach
            </div>
            <div class="grid grid-cols-7 border-b border-zinc-200 py-1 lg:hidden" data-test="calendar-month-picker">
                @for ($offset = 0; $offset < $first->dayOfWeek; $offset++)
                    <span wire:key="month-offset-{{ $offset }}" aria-hidden="true"></span>
                @endfor
                @for ($day = $first; $day->month === $first->month; $day = $day->addDay())
                    @php
                        $count = $this->monthDays->get($day->toDateString())?->count() ?? 0;
                    @endphp
                    <button type="button" wire:key="month-picker-{{ $day->toDateString() }}" wire:click="selectDay('{{ $day->toDateString() }}')"
                        aria-label="{{ $day->format('l, F j, Y').' · '.trans_choice(':count appointment|:count appointments', $count) }}"
                        class="relative flex min-h-11 cursor-pointer items-center justify-center rounded-lg tabular-nums hover:bg-banana/20">
                        <span class="grid size-8 place-items-center rounded-full {{ $day->toDateString() === $today ? 'bg-banana font-bold text-ink' : ($count ? 'bg-wall-teal text-white' : 'text-zinc-600') }}">{{ $day->day }}</span>
                        @if ($count)
                            <span class="absolute bottom-0 size-1.5 rounded-full bg-wall-teal"></span>
                        @endif
                    </button>
                @endfor
            </div>
            <div class="grid grid-cols-1 lg:grid-cols-7">
                @for ($day = $cursor; $day->lessThanOrEqualTo($last); $day = $day->addDay())
                    @php
                        $inMonth = $day->month === $first->month;
                        $held = $inMonth ? ($this->monthDays[$day->toDateString()] ?? collect()) : collect();
                    @endphp
                    <div wire:key="calendar-cell-{{ $day->toDateString() }}" @class([
                        'min-w-0 gap-1 border-b border-zinc-100 p-1.5 lg:flex lg:min-h-24 lg:flex-col lg:border-e',
                        'hidden' => $held->isEmpty(),
                        'grid grid-cols-[3.5rem_minmax(0,1fr)] items-start lg:items-stretch' => $held->isNotEmpty(),
                        'bg-zinc-50 text-zinc-400' => ! $inMonth,
                    ]) data-test="calendar-cell" data-day="{{ $day->toDateString() }}">
                        <button type="button" class="min-h-11 cursor-pointer rounded-lg text-sm tabular-nums hover:bg-banana/30 lg:size-8 lg:min-h-0 lg:self-end lg:rounded-full {{ $day->toDateString() === $today ? 'bg-banana font-bold text-ink' : 'text-zinc-600' }}"
                            wire:click="selectDay('{{ $day->toDateString() }}')" aria-label="{{ $day->format('l, F j, Y') }}">
                            <span class="block font-semibold lg:hidden">{{ $day->format('D') }}</span>
                            {{ $day->day }}
                        </button>
                        @foreach ($held as $appointment)
                            <a wire:key="calendar-cell-appointment-{{ $appointment->id }}" href="{{ $visitUrl($appointment) }}" wire:navigate
                                @class(['col-start-2 block min-w-0 rounded px-2 py-2 leading-tight no-underline lg:px-1.5 lg:py-1', 'bg-emerald-50 text-emerald-900' => $appointment->state === AppointmentState::Booked, 'bg-zinc-100 text-zinc-600' => $appointment->state !== AppointmentState::Booked])
                                data-test="calendar-cell-appointment">
                                <span class="block font-semibold tabular-nums">{{ $appointment->starts_at->copy()->timezone($appointment->timezone)->format('g:i A') }}@isset($states[$appointment->state->value]) &middot; {{ $states[$appointment->state->value] }}@endisset</span>
                                <span class="block lg:truncate">{{ $appointment->account->display_name }}</span>
                                @if ($this->seesOthers)
                                    <span class="block text-xs opacity-80 lg:truncate">{{ $appointment->salesperson_name }}</span>
                                @endif
                            </a>
                        @endforeach
                    </div>
                @endfor
            </div>
        </div>

        @if ($this->monthDays->isEmpty())
            <flux:text data-test="calendar-month-empty">{{ __('No appointments in :month.', ['month' => $first->format('F Y')]) }}</flux:text>
        @endif
    @else
        @if ($show === 'week')
            <div class="grid grid-cols-7 gap-1 sm:gap-2" role="group" aria-label="{{ __('Appointments by day') }}">
                @for ($i = 0; $i < 7; $i++)
                    @php
                        $day = $weekStart->addDays($i);
                        $count = $this->days->get($day->toDateString())?->count() ?? 0;
                    @endphp
                    <button type="button" wire:key="week-{{ $day->toDateString() }}" wire:click="selectDay('{{ $day->toDateString() }}')"
                        aria-label="{{ $day->format('l, F j').' · '.trans_choice(':count appointment|:count appointments', $count) }}"
                        class="flex cursor-pointer flex-col items-center gap-1 rounded-lg border bg-card py-2 text-xs tabular-nums hover:bg-banana/10 {{ $day->isToday() ? 'border-banana ring-1 ring-banana' : 'border-zinc-200' }}">
                        <span class="text-zinc-600">{{ $day->format('D') }}</span>
                        <span class="font-nav text-lg font-semibold">{{ $day->day }}</span>
                        <span class="rounded-full px-2 py-0.5 {{ $count ? 'bg-wall-teal text-white' : 'text-zinc-500' }}">{{ $count }}</span>
                    </button>
                @endfor
            </div>
        @endif
        @if ($this->days->isEmpty())
            <div class="production-card" data-test="calendar-empty">
                <flux:text>{{ $dated ? __('No appointments for these dates.') : __('No upcoming appointments.') }}</flux:text>
            </div>
        @elseif (! $dated && $this->total > self::LIMIT)
            <flux:text data-test="calendar-limited">{{ __('Showing the next :shown of :total appointments.', ['shown' => self::LIMIT, 'total' => $this->total]) }}</flux:text>
        @endif

        @foreach ($this->days as $day => $appointments)
            <div wire:key="calendar-day-{{ $day }}" class="production-card flex flex-col gap-3" data-test="calendar-day">
                <h2 class="production-title">{{ $dated ? CarbonImmutable::parse($day)->format('l, F j, Y') : $day }}</h2>

                <ul class="divide-y divide-zinc-200">
                    @foreach ($appointments as $appointment)
                        @php
                            $startsAt = $appointment->starts_at->copy()->timezone($appointment->timezone);
                            $endsAt = $appointment->ends_at->copy()->timezone($appointment->timezone);
                        @endphp

                        <li wire:key="calendar-appointment-{{ $appointment->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="calendar-appointment">
                            <div class="min-w-0">
                                <div class="font-medium tabular-nums text-ink">
                                    {{ $startsAt->format('g:i A') }} {{ __('to') }} {{ $endsAt->format('g:i A T') }}
                                    @if ($appointment->state !== AppointmentState::Booked)
                                        <flux:badge size="sm">{{ $appointment->state === AppointmentState::Run ? __('Ran') : __('No-show') }}</flux:badge>
                                    @endif
                                </div>
                                <a href="{{ $visitUrl($appointment) }}" wire:navigate class="font-semibold text-wall-teal underline">
                                    {{ $appointment->account->display_name }}
                                </a>
                                <div class="text-sm text-zinc-700">{{ $appointment->property->summary() }}</div>
                            </div>

                            <div class="text-right text-sm text-zinc-700">
                                <div>{{ $appointment->location->name }}</div>
                                @if ($this->seesOthers)
                                    <div data-test="calendar-salesperson">{{ $appointment->salesperson_name }}</div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    @endif

    @if ($this->toRebook->isNotEmpty())
        <div class="flex flex-col gap-3 rounded-xl border border-zinc-200 bg-card p-5" data-test="calendar-to-rebook">
            <div>
                <flux:heading size="lg" level="2">{{ __('To rebook') }}</flux:heading>
                <flux:subheading>{{ __('Leads whose appointment was cancelled and that are waiting for a new one, longest-waiting first.') }}</flux:subheading>
            </div>

            <ul class="divide-y divide-zinc-200">
                @foreach ($this->toRebook as $cancelled)
                    <li wire:key="calendar-rebook-{{ $cancelled->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="calendar-rebook">
                        <div class="min-w-0">
                            <a href="{{ route('leads.show', $cancelled->lead_id) }}" wire:navigate class="font-semibold text-wall-teal underline">
                                {{ $cancelled->account->display_name }}
                            </a>
                            <div class="text-sm text-zinc-700">{{ $cancelled->property->summary() }}</div>
                            <div class="text-sm text-zinc-700" data-test="calendar-rebook-cancelled">
                                {{ $cancelled->state === AppointmentState::NoShow ? __('No-show') : __('Cancelled') }}@if ($cancelled->state_changed_at !== null) <x-local-time :at="$cancelled->state_changed_at" />@endif
                                @if ($cancelled->cancellation_reason_name !== null)
                                    &middot; {{ $cancelled->cancellation_reason_name }}
                                @endif
                            </div>
                            @php($daysLeft = ReleaseCancelledLead::daysLeft($cancelled->lead, $this->releaseDays, now()))
                            <div @class(['text-sm', 'font-semibold text-ink' => $daysLeft <= ContactCenterSettings::RELEASE_WARNING_DAYS, 'text-zinc-700' => $daysLeft > ContactCenterSettings::RELEASE_WARNING_DAYS]) data-test="calendar-rebook-days-left">
                                {{ $daysLeft === 0
                                    ? __('Goes back to the Contact Center today.')
                                    : trans_choice('{1} Goes back to the Contact Center in 1 day unless it is booked again.|[2,*] Goes back to the Contact Center in :count days unless it is booked again.', $daysLeft, ['count' => $daysLeft]) }}
                            </div>
                        </div>

                        <div class="text-right text-sm text-zinc-700">
                            <div>{{ $cancelled->location->name }}</div>
                            @if ($this->seesOthers)
                                <div data-test="calendar-rebook-salesperson">{{ $cancelled->salesperson_name }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($this->pendingBids->isNotEmpty())
        <div class="flex flex-col gap-3 rounded-xl border border-zinc-200 bg-card p-5" data-test="calendar-pending">
            <div>
                <flux:heading size="lg" level="2">{{ __('Pending bids') }}</flux:heading>
                <flux:subheading>{{ __('Leads with an estimate still pending, soonest to expire first. When the last one expires the lead goes to the Contact Center for rehash, unless a return visit is booked or it is sold or lost.') }}</flux:subheading>
            </div>

            <ul class="divide-y divide-zinc-200">
                @foreach ($this->pendingBids as $pendingLead)
                    {{-- Placed by the bid's own last day: the latest of what is pending. --}}
                    @php($latestPending = $pendingLead->proposals->sortBy('valid_until')->last())
                    @php($ownedUntil = $latestPending === null ? null : ProposalValidity::of($latestPending))
                    @php($daysLeft = $ownedUntil === null ? null : (int) ProposalValidity::today($pendingLead->location)->diffInDays($ownedUntil))
                    <li wire:key="calendar-pending-{{ $pendingLead->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="calendar-pending-lead">
                        <div class="min-w-0">
                            <a href="{{ route('leads.show', $pendingLead) }}" wire:navigate class="font-semibold text-wall-teal underline">
                                {{ $pendingLead->account?->display_name ?? $pendingLead->displayName() ?? __('Lead') }}
                            </a>
                            @if ($pendingLead->property !== null)
                                <div class="text-sm text-zinc-700">{{ $pendingLead->property->summary() }}</div>
                            @endif
                            @foreach ($pendingLead->proposals as $pendingProposal)
                                <div class="text-sm text-zinc-700" wire:key="calendar-pending-proposal-{{ $pendingProposal->id }}" data-test="calendar-pending-proposal">
                                    {{ $pendingProposal->name }}, {{ $pendingProposal->price() }}@if ($pendingProposal->objection_name !== null) &middot; {{ __('Main objection: :objection', ['objection' => $pendingProposal->objection_name]) }}@endif
                                </div>
                            @endforeach
                            @if ($ownedUntil !== null)
                                <div @class(['text-sm', 'font-semibold text-ink' => $daysLeft <= ContactCenterSettings::PENDING_WARNING_DAYS, 'text-zinc-700' => $daysLeft > ContactCenterSettings::PENDING_WARNING_DAYS]) data-test="calendar-pending-days-left">
                                    {{ ProposalValidity::label($ownedUntil, $pendingLead->location) }}
                                </div>
                            @endif
                        </div>

                        <div class="text-right text-sm text-zinc-700">
                            <div>{{ $pendingLead->location?->name }}</div>
                            @if ($this->seesOthers)
                                <div data-test="calendar-pending-salesperson">{{ $pendingLead->assignee?->name }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($this->released->isNotEmpty())
        <div class="flex flex-col gap-3 rounded-xl border border-zinc-200 bg-card p-5" data-test="calendar-released">
            <div>
                <flux:heading size="lg" level="2">{{ $this->seesOthers ? __('Released to the Contact Center') : __('Released from you') }}</flux:heading>
                <flux:subheading>{{ __('Leads that were not booked again, sold or lost in time. The call center is working them. The salesperson a lead was released from can take it back from the lead if the customer comes back to them.') }}</flux:subheading>
            </div>

            <ul class="divide-y divide-zinc-200">
                @foreach ($this->released as $lead)
                    <li wire:key="calendar-released-{{ $lead->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-test="calendar-released-lead">
                        <div class="min-w-0">
                            <a href="{{ route('leads.show', $lead) }}" wire:navigate class="font-semibold text-wall-teal underline">
                                {{ $lead->account?->display_name ?? $lead->displayName() ?? __('No name given') }}
                            </a>
                            @if ($lead->property !== null)
                                <div class="text-sm text-zinc-700">{{ $lead->property->summary() }}</div>
                            @endif
                            <div class="text-sm text-zinc-700">
                                {{ __('Released') }}@if ($lead->released_from_sales_at !== null) <x-local-time :at="$lead->released_from_sales_at" />@endif
                            </div>
                        </div>

                        <div class="text-right text-sm text-zinc-700">
                            <div>{{ $lead->location?->name }}</div>
                            @if ($this->seesOthers)
                                <div data-test="calendar-released-from">{{ $lead->releasedFrom?->name }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>
