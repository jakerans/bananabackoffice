<?php

use App\Enums\AppointmentState;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProposalResult;
use App\Models\Appointment;
use App\Models\Estimate;
use App\Models\Location;
use App\Models\User;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Money;
use App\Support\Sales\AppointmentDays;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Builder;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Sales > Workspace > Today (docs/slice-34-sales-workspace-plan.md, step
 * 34a; decision 212): the salesperson's day. Their appointments today, run,
 * going on or still to come, then the next seven days; each with the
 * customer, the address and the time, each estimate on the Lead and where it
 * stands, whether a report is due, and one tap to the estimate, the
 * presentation or the report. Reports still due from earlier days come
 * first.
 *
 * Anyone in Sales sees their own appointments at the Locations where they may
 * see Leads; a manager sees anyone's at the Locations where they manage
 * appointments, and chooses whose day it is, or everyone's. As Sales >
 * Calendar.
 */
return new #[Title('Sales visits')] class extends Component {
    /** How many days after today are shown (decision 212, question 1). */
    public const int DAYS_AHEAD = 7;

    /** Whose day a manager is looking at: a salesperson's id, or "everyone". Empty for their own. */
    #[Url(except: '')]
    public string $who = '';

    public function mount(): void
    {
        $this->authorize(Permission::SalesAccess);
    }

    #[Computed]
    public function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    /**
     * @return list<int>
     */
    #[Computed]
    public function managed(): array
    {
        return array_values($this->user->locationsWhere(Permission::ManageAppointments)
            ->map(fn (Location $location): int => $location->id)->all());
    }

    /**
     * Whose appointments are shown: one salesperson, or null for everyone at the Locations managed.
     */
    #[Computed]
    public function salespersonId(): ?int
    {
        if ($this->managed === []) {
            return $this->user->id;
        }

        return match (true) {
            $this->who === 'everyone' => null,
            ctype_digit($this->who) => (int) $this->who,
            default => $this->user->id,
        };
    }

    /**
     * The appointments this person may see.
     *
     * @return Builder<Appointment>
     */
    private function visible(): Builder
    {
        $managed = $this->managed;
        $viewable = $this->user->locationsWhere(Permission::ViewLeads)->modelKeys();
        $user = $this->user;

        return Appointment::query()
            ->where(function (Builder $visible) use ($user, $managed, $viewable): void {
                $visible
                    ->whereIn('location_id', $managed)
                    ->orWhere(fn (Builder $own) => $own->where('salesperson_id', $user->id)->whereIn('location_id', $viewable));
            })
            ->when($this->salespersonId !== null, fn (Builder $query) => $query->where('salesperson_id', $this->salespersonId));
    }

    /**
     * The salespeople a manager can choose from: those with appointments in these days at the Locations they manage.
     *
     * @return Collection<int, string>
     */
    #[Computed]
    public function people(): Collection
    {
        if ($this->managed === []) {
            return collect();
        }

        return Appointment::query()
            ->whereIn('location_id', $this->managed)
            ->whereNotNull('salesperson_id')
            ->whereBetween('starts_at', [now()->subDays(2), now()->addDays(self::DAYS_AHEAD + 2)])
            ->orderBy('salesperson_name')
            ->pluck('salesperson_name', 'salesperson_id')
            ->put($this->user->id, $this->user->name)
            ->sort();
    }

    /**
     * Today's appointments and the next seven days', grouped by their day in
     * their own Location's time. Today keeps the ones already run or missed;
     * later days only the ones that still stand.
     *
     * @return Collection<string, Collection<int, Appointment>>
     */
    #[Computed]
    public function days(): Collection
    {
        $appointments = $this->visible()->select('appointments.*')
            ->selectSub(\Illuminate\Support\Facades\DB::table('appointment_report_drafts')->select('revision')->whereColumn('appointment_id', 'appointments.id')->where('user_id', $this->user->id), 'my_draft_revision')
            ->whereIn('state', [AppointmentState::Booked, AppointmentState::Run, AppointmentState::NoShow])
            ->whereBetween('starts_at', [now()->subDay(), now()->addDays(self::DAYS_AHEAD + 1)])
            ->with(['account', 'property', 'location', 'lead.account' => fn ($accounts) => $accounts->visibleTo($this->user), 'lead.discovery', 'lead.estimates.options', 'lead.estimates.proposal.agreement', 'lead.estimates.proposal.option'])
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();

        $visible = $appointments->filter(function (Appointment $appointment): bool {
            $offset = (int) $this->today($appointment)->diffInDays($appointment->starts_at->copy()->timezone($appointment->timezone)->startOfDay());

            return $offset >= 0 && $offset <= self::DAYS_AHEAD && ($offset === 0 || $appointment->stands());
        });

        return AppointmentDays::group($visible)->sortKeys();
    }

    /**
     * Reports still due from before today: appointments nobody has marked run
     * or no-show, and the rest of a report after the customer signed.
     *
     * @return Collection<int, Appointment>
     */
    #[Computed]
    public function earlierReports(): Collection
    {
        return $this->visible()
            ->whereHas('lead', fn (Builder $lead) => $lead->visibleTo($this->user)
                ->whereColumn('leads.account_id', 'appointments.account_id')
                ->whereColumn('leads.location_id', 'appointments.location_id'))
            ->where(function (Builder $due): void {
                $due->where(fn (Builder $waiting) => $waiting->awaitingCloseOutAt(now())->whereHas('lead', fn (Builder $lead) => $lead->where('status', LeadStatus::AppointmentBooked)))
                    ->orWhere(fn (Builder $rest) => $rest->where('state', AppointmentState::Run)->where('rest_of_report_due', true));
            })
            ->with(['account', 'location', 'lead.location', 'lead.estimates.options', 'lead.estimates.proposal'])
            ->orderBy('starts_at')
            ->get()
            ->filter(fn (Appointment $appointment): bool => $appointment->starts_at->copy()->timezone($appointment->timezone)->startOfDay()->lt($this->today($appointment))
                && $this->user->can('closeOutAppointment', [$appointment->lead, $appointment]))
            ->values();
    }

    /** @return Collection<int, \App\Models\Proposal> Open callbacks owned by the salesperson selected on Today. */
    #[Computed]
    public function callbacks(): Collection
    {
        $managed = $this->managed;
        $actor = $this->user;

        return \App\Models\Proposal::query()->counted()->where('result', ProposalResult::Pending)
            ->whereNotNull('follow_up_on')->whereDate('follow_up_on', '<=', now()->addDays(self::DAYS_AHEAD + 1))
            ->whereHas('lead', function (Builder $lead) use ($managed, $actor): void {
                $lead->visibleTo($actor)->whereIn('status', [LeadStatus::AppointmentRun, LeadStatus::AppointmentBooked, LeadStatus::Sold])
                    ->where(fn (Builder $who) => $who->where('assigned_user_id', $actor->id)->orWhereIn('location_id', $managed))
                    ->when($this->salespersonId !== null, fn (Builder $query) => $query->where('assigned_user_id', $this->salespersonId));
            })
            ->with(['lead.account', 'lead.assignee', 'lead.location'])->orderBy('follow_up_on')->orderBy('id')->get()
            ->filter(fn (\App\Models\Proposal $proposal): bool => $actor->can('manageProposals', $proposal->lead) && $proposal->follow_up_on?->toDateString() <= \App\Support\Proposals\ProposalValidity::today($proposal->lead->location)->addDays(self::DAYS_AHEAD)->toDateString())
            ->values();
    }

    /**
     * The start of today where the appointment is.
     */
    private function today(Appointment $appointment): CarbonInterface
    {
        return now()->timezone($appointment->timezone)->startOfDay();
    }

    /**
     * How the day's heading reads: Today, Tomorrow, or the day and date.
     */
    public function dayLabel(string $date, Appointment $first): string
    {
        $offset = (int) $this->today($first)->diffInDays(Date::parse($date, $first->timezone)->startOfDay());

        return match ($offset) {
            0 => __('Today'),
            1 => __('Tomorrow'),
            default => Date::parse($date)->format('l, F j'),
        };
    }

    /**
     * Where the appointment stands, and the badge's colour.
     *
     * @return array{0: string, 1: string}
     */
    public function standing(Appointment $appointment): array
    {
        $now = now();

        return match (true) {
            $appointment->state === AppointmentState::Run && $appointment->rest_of_report_due => [__('Signed. Finish the report'), 'amber'],
            $appointment->state === AppointmentState::Run => [__('Run'), 'zinc'],
            $appointment->state === AppointmentState::NoShow => [__('No-show'), 'zinc'],
            $appointment->starts_at->gt($now) => [__('Upcoming'), 'sky'],
            $appointment->ends_at->gt($now) => [__('Going on now'), 'green'],
            default => [__('Report due'), 'amber'],
        };
    }

    /**
     * Whether the appointment's report is waiting: the whole of it, or the rest after signing.
     */
    public function reportDue(Appointment $appointment): bool
    {
        return VisitContext::reportIsDue($appointment->lead, $appointment)
            && $this->user->can('closeOutAppointment', [$appointment->lead, $appointment]);
    }

    /**
     * Where an estimate stands, and the badge's colour.
     *
     * @return array{0: string, 1: string}
     */
    public function estimateStage(Estimate $estimate): array
    {
        $proposal = $estimate->proposal;

        return match (true) {
            $proposal?->result === ProposalResult::Sold && $proposal->agreement !== null => [__('Signed: :option, :amount', ['option' => $proposal->option->name ?? __('an option'), 'amount' => $proposal->soldFor()]), 'emerald'],
            $proposal?->result === ProposalResult::Sold => [__('Sold: :option, :amount', ['option' => $proposal->option->name ?? __('an option'), 'amount' => $proposal->soldFor()]), 'emerald'],
            $proposal?->result === ProposalResult::Lost => [__('Lost'), 'rose'],
            $proposal !== null => [__('Presented, pending'), 'amber'],
            (int) $estimate->options->max('total_cents') <= 0 => [__('Not priced yet'), 'zinc'],
            default => [__('Built, not presented'), 'sky'],
        };
    }

    /**
     * The estimate's price, or its options' range.
     */
    public function range(Estimate $estimate): string
    {
        $from = (int) $estimate->options->min('total_cents');
        $to = (int) $estimate->options->max('total_cents');

        return $from === $to ? Money::format($to) : __(':from to :to', ['from' => Money::format($from), 'to' => Money::format($to)]);
    }
}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-6" data-test="sales-workspace">
    @php
        $estimateOrigin = array_filter(['from' => 'visits', 'who' => $who]);
    @endphp
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="font-nav text-2xl font-bold tracking-tight sm:text-3xl">{{ __('Sales visits') }}</h1>
            <flux:subheading class="mt-1 max-w-2xl">{{ __('Find visit reports due from earlier days and appointments across your sales locations for today and the next :days days.', ['days' => $this::DAYS_AHEAD]) }}</flux:subheading>
        </div>

        @if ($this->managed !== [])
            <flux:select wire:model.live="who" :label="__('Salesperson')" class="min-w-56" data-test="workspace-who">
                <flux:select.option value="">{{ __('Mine') }}</flux:select.option>
                <flux:select.option value="everyone">{{ __('Everyone at my locations') }}</flux:select.option>
                @foreach ($this->people as $id => $name)
                    @if ($id !== $this->user->id)
                        <flux:select.option :value="(string) $id">{{ $name }}</flux:select.option>
                    @endif
                @endforeach
            </flux:select>
        @endif
    </div>

    @if ($this->days->isNotEmpty() && ($this->callbacks->isNotEmpty() || $this->earlierReports->isNotEmpty()))
        <nav aria-label="{{ __('On this page') }}" class="flex flex-wrap items-center gap-x-5 gap-y-1 border-b border-zinc-200 text-sm">
            <flux:link href="#sales-appointments" class="inline-flex min-h-11 items-center">{{ __('Appointments') }}</flux:link>
            @if ($this->callbacks->isNotEmpty())
                <flux:link href="#sales-callbacks" class="inline-flex min-h-11 items-center">{{ __('Customer callbacks') }}</flux:link>
            @endif
            @if ($this->earlierReports->isNotEmpty())
                <flux:link href="#sales-overdue-reports" class="inline-flex min-h-11 items-center">{{ __('Visit reports due') }}</flux:link>
            @endif
        </nav>
    @endif

    @if ($this->callbacks->isNotEmpty())
        <section id="sales-callbacks" class="scroll-mt-20 space-y-3 rounded-xl border border-zinc-200 bg-card p-4" data-test="sales-callbacks">
            <flux:heading level="2">{{ __('Customer callbacks') }}</flux:heading>
            <ul class="space-y-3">
                @foreach ($this->callbacks as $callback)
                    @php
                        $customer = $callback->lead;
                    @endphp
                    <li wire:key="callback-{{ $callback->id }}" class="flex flex-wrap items-center justify-between gap-2">
                        <div><strong>{{ $customer->displayName() }}</strong><flux:text>{{ $callback->follow_up_on->format('D, M j') }} · {{ $customer->assignee?->name }} · {{ $customer->location?->name }}</flux:text></div>
                        <flux:button size="sm" :href="($customer->account && $this->user->can('viewJourney', $customer->account) ? route('customers.journey', ['account' => $customer->account_id, 'lead' => $customer->id, 'stage' => 'estimate']) : route('leads.show', $customer)).'#estimate-follow-up-'.$callback->id" wire:navigate>{{ __('Open callback') }}</flux:button>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($this->earlierReports->isNotEmpty())
        <div id="sales-overdue-reports" class="flex scroll-mt-20 flex-col gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4" data-test="earlier-reports">
            <flux:heading level="2">{{ __('Visit reports due') }}</flux:heading>
            <ul class="flex flex-col gap-2">
                @foreach ($this->earlierReports as $due)
                    @php
                        $lead = $due->lead;
                        $presentable = $due->stands() && $this->user->can('manageProposals', $lead)
                            ? VisitContext::estimatesForVisit($lead, $due)->filter(fn (Estimate $estimate): bool => $estimate->options->max('total_cents') > 0)
                            : collect();
                    @endphp
                    <li id="visit-{{ $due->id }}" wire:key="earlier-{{ $due->id }}" class="flex flex-wrap items-center justify-between gap-3 border-t border-amber-200 py-2 text-sm text-ink">
                        <div>
                            @can('viewJourney', $due->account)
                                <flux:link :href="route('customers.journey', ['account' => $due->account_id, 'lead' => $lead->id, 'stage' => 'appointment', 'appointment' => $due->id])" wire:navigate class="font-semibold">{{ $due->account->display_name }}</flux:link>
                            @else
                                <span class="font-semibold">{{ $due->account?->display_name ?? __('Lead #:id', ['id' => $lead->id]) }}</span>
                            @endcan
                            <flux:text>{{ $due->starts_at->copy()->timezone($due->timezone)->format('D, M j \a\t g:i A T') }} &middot; {{ $due->location->name }}@if ($this->salespersonId === null) &middot; {{ $due->salesperson_name }}@endif</flux:text>
                        </div>
                        <div class="flex flex-col items-start gap-2">
                            @if ($presentable->count() > 1)
                                <span class="font-medium">{{ __('Choose an estimate to present') }}</span>
                            @endif
                            <div class="flex flex-wrap gap-2">
                                @foreach ($presentable as $estimate)
                                    <flux:button size="sm" :href="route('leads.estimate.present', [$lead, $estimate, 'appointment' => $due->id, ...$estimateOrigin])" wire:navigate>
                                        {{ $loop->count === 1 ? __('Present estimate') : __('Present #:id · :options', ['id' => $estimate->id, 'options' => $estimate->options->where('total_cents', '>', 0)->pluck('name')->implode(' / ')]) }}
                                    </flux:button>
                                @endforeach
                                <flux:button size="sm" variant="primary" :href="route('leads.report', [$lead, $due])" wire:navigate>{{ __('Finish visit report') }}</flux:button>
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @forelse ($this->days as $date => $appointments)
        <div @if ($loop->first) id="sales-appointments" @endif class="flex scroll-mt-20 flex-col gap-3" wire:key="day-{{ $date }}" data-test="workspace-day-{{ $date }}">
            <flux:heading size="lg" level="2" :id="$loop->first && $this->earlierReports->isEmpty() ? 'sales-overdue-reports' : null" class="flex scroll-mt-20 items-center gap-2 font-nav tracking-tight">
                <flux:icon.calendar-days class="size-5 text-wall-teal" />
                {{ $this->dayLabel($date, $appointments->first()) }}
                <span class="rounded-full bg-ink/5 px-2.5 py-1 text-xs tabular-nums">{{ $appointments->count() }}</span>
            </flux:heading>

            @foreach ($appointments as $appointment)
                @php
                    $lead = $appointment->lead;
                    $canOpenCustomer = $lead?->account !== null && $appointment->location_id === $lead->location_id && $appointment->account_id === $lead->account_id;
                    $shownEstimates = VisitContext::estimatesForVisit($lead, $appointment);
                    $hasVisitEstimate = $shownEstimates->isNotEmpty();
                    $discovery = $lead?->discovery;
                    $visitStarted = $hasVisitEstimate || ($discovery !== null && (! $appointment->followsAnother() || $discovery->updated_at?->gte($appointment->starts_at)));
                    $visitUrl = $canOpenCustomer
                        ? route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => $hasVisitEstimate ? 'estimate' : 'appointment', 'appointment' => $appointment->id])
                        : route('leads.show', $appointment->lead_id);
                    [$standing, $standingColor] = $this->standing($appointment);
                    $local = $appointment->starts_at->copy()->timezone($appointment->timezone);
                    $hasDraft = (int) $appointment->getAttribute('my_draft_revision') > 0;
                    $reportDue = $this->reportDue($appointment);
                    $finishReport = $reportDue && ($hasDraft || $appointment->ends_at->isPast() || ! $appointment->stands());
                    $canPresent = $this->user->can('manageProposals', $lead);
                    $visitAction = $visitStarted ? __('Resume visit') : __('Start visit');
                    $actionUrl = $visitUrl;
                    if ($canOpenCustomer && $canPresent && ! $finishReport && $appointment->stands() && $appointment->followsAnother()
                        && $appointment->salesperson_id !== null && $appointment->salesperson_id === $lead->assigned_user_id) {
                        $presentation = LeadJourneyStep::presentation($lead, $appointment, $this->user, $shownEstimates, $estimateOrigin);
                        if ($presentation !== null) {
                            $visitAction = $presentation['action'];
                            $actionUrl = $presentation['url'];
                        }
                    }
                @endphp
                <article id="visit-{{ $appointment->id }}" wire:key="appointment-{{ $appointment->id }}" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="workspace-appointment-{{ $appointment->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 grow">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="rounded-md bg-banana/20 px-2.5 py-1 font-nav text-base font-semibold tabular-nums text-ink">{{ $local->format('g:i A T') }}</span>
                                <flux:badge size="sm" :color="$standingColor" data-test="appointment-standing">{{ $standing }}</flux:badge>
                                @if ($appointment->followsAnother())<span class="text-sm text-zinc-600">{{ __('Return visit') }}</span>@endif
                            </div>
                            <flux:link :href="$visitUrl" wire:navigate class="mt-2 inline-block font-nav text-lg font-semibold tracking-tight text-ink! no-underline! hover:text-wall-teal!">
                                {{ $appointment->account?->display_name ?? $lead?->displayName() ?? __('Lead #:id', ['id' => $appointment->lead_id]) }}
                            </flux:link>
                            <flux:text class="text-sm">
                                {{ $appointment->location->name }}@if ($appointment->property !== null) &middot; {{ $appointment->property->summary() }}@endif
                            </flux:text>
                            @if ($this->salespersonId === null)
                                <flux:text class="text-sm">{{ $appointment->salesperson_name }}</flux:text>
                            @endif
                        </div>

                        @if ($appointment->stands() && $canOpenCustomer)
                            <flux:button size="sm" :variant="$finishReport ? 'outline' : 'primary'" :href="$actionUrl" wire:navigate data-test="workspace-visit-{{ $appointment->id }}">{{ $visitAction }}</flux:button>
                        @endif

                        @if ($reportDue)
                            <flux:button size="sm" :variant="$finishReport || ! $canOpenCustomer ? 'primary' : 'outline'" :href="route('leads.report', [$appointment->lead_id, $appointment->id])" wire:navigate data-test="workspace-report-{{ $appointment->id }}">
                                {{ $hasDraft ? __('Resume visit report') : ($appointment->rest_of_report_due ? __('Finish the report') : __('After-action report')) }}
                            </flux:button>
                        @endif
                    </div>

                    <div class="flex flex-col gap-2 border-t border-zinc-200 pt-3">
                        @forelse ($shownEstimates as $estimate)
                            @php([$stage, $stageColor] = $this->estimateStage($estimate))
                            <div wire:key="workspace-estimate-{{ $estimate->id }}" class="flex flex-wrap items-center justify-between gap-2" data-test="workspace-estimate-{{ $estimate->id }}">
                                <div class="flex min-w-0 flex-wrap items-center gap-2">
                                    <span class="text-sm font-medium text-ink">{{ __(':type estimate', ['type' => $estimate->estimate_type->label()]) }}@if ($shownEstimates->count() > 1) · #{{ $estimate->id }} · {{ $estimate->options->pluck('name')->implode(' / ') }}@endif</span>
                                    @if ((int) $estimate->options->max('total_cents') > 0)
                                        <span class="text-sm tabular-nums text-zinc-700">{{ $this->range($estimate) }}</span>
                                    @endif
                                    <flux:badge size="sm" :color="$stageColor" data-test="estimate-stage">{{ $stage }}</flux:badge>
                                </div>
                                <div class="flex flex-wrap gap-2">
                                    <flux:button size="sm" :href="route('leads.estimate', [$appointment->lead_id, $estimate, 'appointment' => $appointment->id, ...$estimateOrigin])" wire:navigate>{{ __('Open estimate') }}</flux:button>
                                    @if ($canPresent && (int) $estimate->options->max('total_cents') > 0 && ! $estimate->isSettled()
                                        && $actionUrl !== route('leads.estimate.present', [$lead, $estimate, 'appointment' => $appointment->id, ...$estimateOrigin]))
                                        <flux:button size="sm" :href="route('leads.estimate.present', [$appointment->lead_id, $estimate, 'appointment' => $appointment->id, ...$estimateOrigin])" wire:navigate data-test="workspace-present-{{ $estimate->id }}">{{ __('Present to homeowner') }}</flux:button>
                                    @endif
                                </div>
                            </div>
                        @empty
                            <div class="flex flex-wrap items-center justify-between gap-2" data-test="workspace-no-estimate">
                                <flux:text class="text-sm">{{ __('No estimate yet.') }}</flux:text>
                                <flux:button size="sm" :href="$canOpenCustomer ? route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'estimate', 'appointment' => $appointment->id]).'#estimates' : route('leads.show', $lead).'#estimates'" wire:navigate>{{ __('Create estimate') }}</flux:button>
                            </div>
                        @endforelse

                        @if ($lead !== null && $lead->estimates->count() > $shownEstimates->count())
                            <flux:link :href="$canOpenCustomer ? route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'estimate']) : route('leads.show', $lead).'#estimates'" wire:navigate class="self-start text-sm">{{ __('View all estimates for this inquiry') }}</flux:link>
                        @endif

                        {{-- Discovery, written during the appointment (step 34b). --}}
                        <div class="flex flex-wrap items-center justify-between gap-2" data-test="workspace-discovery-{{ $appointment->id }}">
                            <flux:text class="text-sm">{{ __('Discovery: :count of 5 written down', ['count' => count($lead?->discovery?->answered() ?? [])]) }}</flux:text>
                            <flux:button size="sm" variant="ghost" :href="$canOpenCustomer ? route('customers.journey', ['account' => $lead->account_id, 'lead' => $lead->id, 'stage' => 'appointment', 'appointment' => $appointment->id]).'#discovery' : route('leads.show', $lead).'#discovery'" wire:navigate>{{ __('Discovery') }}</flux:button>
                        </div>
                    </div>
                </article>
            @endforeach
        </div>
    @empty
        <div @if ($this->earlierReports->isEmpty()) id="sales-overdue-reports" @endif class="flex scroll-mt-20 flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 bg-card px-6 py-12 text-center" data-test="workspace-empty">
            <flux:heading size="lg">{{ __('No appointments today or in the next :days days', ['days' => $this::DAYS_AHEAD]) }}</flux:heading>
            @if ($this->managed !== [] && $this->salespersonId !== null)
                <flux:button wire:click="$set('who', 'everyone')">{{ __('View team visits') }}</flux:button>
            @else
                <flux:link :href="route('sales.calendar')" wire:navigate>{{ __('Open the sales calendar') }}</flux:link>
            @endif
        </div>
    @endforelse
</section>
