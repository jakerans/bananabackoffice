<?php

use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Project;
use App\Models\ProjectJobCostingStep;
use App\Models\Proposal;
use App\Models\WarrantyCase;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Sales\VisitContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Customer')] class extends Component {
    public const array STAGES = [
        'lead' => 'Lead',
        'appointment' => 'Appointment',
        'estimate' => 'Estimate',
        'handoff' => 'Sales handoff',
        'production' => 'Production',
        'completion' => 'Completion',
    ];

    #[Locked]
    public Account $account;

    #[Locked]
    public ?int $leadId = null;

    #[Locked]
    public ?int $projectId = null;

    #[Locked]
    public ?int $appointmentId = null;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    #[Locked]
    public ?string $stage = null;

    #[Locked]
    public bool $paymentsOpen = false;

    public function mount(Account $account): void
    {
        $this->authorize('viewJourney', $account);
        $this->account = $account;
        $params = request()->query();

        if (isset($params['stage'])) {
            abort_unless(is_string($params['stage']) && isset(self::STAGES[$params['stage']]), 404);
            $this->stage = $params['stage'];
        }

        $this->leadId = $this->recordId($params['lead'] ?? null);
        $this->projectId = $this->recordId($params['project'] ?? null);
        $this->appointmentId = $this->recordId($params['appointment'] ?? null);
        $this->paymentsOpen = ($params['panel'] ?? null) === 'payments';
        abort_if($this->paymentsOpen && $this->projectId === null, 404);
        $this->queueContext = ProjectQueueReturn::parameters($params, Auth::user());
    }

    public function hydrate(): void
    {
        $this->authorize('viewJourney', $this->account);
    }

    private function recordId(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }

    /** @return Collection<int, Lead> */
    #[Computed]
    public function leads(): Collection
    {
        return $this->account->leads()->visibleTo(Auth::user())
            ->with(['location', 'services', 'property'])->orderByDesc('received_at')->orderByDesc('id')->get();
    }

    /** @return Collection<int, Project> */
    #[Computed]
    public function jobs(): Collection
    {
        return $this->account->projects()->visibleOnJourneyTo(Auth::user())
            ->addSelect(['latest_costing_status' => ProjectJobCostingStep::query()->select('kind')
                ->whereColumn('project_id', 'projects.id')->latest('id')->limit(1)])
            ->withExists(['handoff', 'warrantyCases as has_open_warranty' => fn ($cases) => $cases->whereIn('state', [WarrantyCase::OPEN, WarrantyCase::SCHEDULED])])
            ->with(['location', 'property', 'services'])->orderByDesc('sold_at')->orderByDesc('id')->get();
    }

    /** @return Collection<int, Lead> */
    #[Computed]
    public function separateInquiries(): Collection
    {
        // A corrected sale remains a historical job. Its reopened inquiry also remains selectable.
        return $this->leads->whereNotIn('id', $this->jobs->whereNull('cancelled_at')->pluck('lead_id'))->values();
    }

    private function isActiveWork(Lead|Project $record): bool
    {
        if ($record instanceof Lead) {
            return $record->status->isActive();
        }

        return ! $record->isCancelled() && ($record->latest_costing_status !== ProjectJobCostingStep::KIND_CLOSED || $record->has_open_warranty);
    }

    /** @return array{active: \Illuminate\Support\Collection<int, Lead|Project>, previous: \Illuminate\Support\Collection<int, Lead|Project>} */
    #[Computed]
    public function workGroups(): array
    {
        $items = $this->separateInquiries->toBase()->concat($this->jobs);
        [$active, $previous] = $items->partition(fn (Lead|Project $record): bool => $this->isActiveWork($record));

        return ['active' => $active->values(), 'previous' => $previous->values()];
    }

    #[Computed]
    public function requestedVisit(): ?Appointment
    {
        if ($this->appointmentId === null) {
            return null;
        }

        return Appointment::query()->where('account_id', $this->account->id)->whereIn('lead_id', $this->leads->modelKeys())
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())->findOrFail($this->appointmentId);
    }

    /** Jobs sold at this visit, without attributing a later signature to an earlier presentation.
     * @return Collection<int, Project>
     */
    #[Computed]
    public function visitJobs(): Collection
    {
        $visit = $this->requestedVisit;
        if ($visit === null) {
            return new Collection;
        }

        $proposals = Proposal::query()->where('lead_id', $visit->lead_id)->where('account_id', $visit->account_id)->where('location_id', $visit->location_id)
            ->where(fn ($sales) => $sales->whereHas('agreement', fn ($agreement) => $agreement->where('appointment_id', $visit->id))
                ->orWhere(fn ($manual) => $manual->whereDoesntHave('agreement')
                    ->whereHas('appointments', fn ($visits) => $visits->whereKey($visit->id))
                    ->whereDoesntHave('appointments', fn ($visits) => $visits->whereKeyNot($visit->id))))
            ->pluck('id');

        return $this->jobs->where('lead_id', $visit->lead_id)->where('location_id', $visit->location_id)->whereIn('proposal_id', $proposals)->values();
    }

    /** @return array{lead: ?Lead, job: ?Project} */
    #[Computed]
    public function selection(): array
    {
        $lead = $this->leadId === null ? null : $this->leads->find($this->leadId);
        $job = $this->projectId === null ? null : $this->jobs->find($this->projectId);
        abort_if(($this->leadId !== null && $lead === null) || ($this->projectId !== null && $job === null), 404);
        $visit = $this->requestedVisit;
        if ($visit !== null) {
            abort_if(($lead !== null && $visit->lead_id !== $lead->id) || ($job !== null && ! $this->visitJobs->contains($job)), 404);
            $lead ??= $this->leads->find($visit->lead_id);
        }

        if ($job !== null) {
            abort_if($lead !== null && $job->lead_id !== $lead->id, 404);
            $lead ??= $this->leads->find($job->lead_id);
        } elseif ($lead !== null) {
            $related = ($visit === null ? $this->jobs : $this->visitJobs)->where('lead_id', $lead->id)->whereNull('cancelled_at');
            $job = $related->count() === 1 ? $related->first() : null;
        } else {
            $choices = $this->workGroups['active']->isNotEmpty() ? $this->workGroups['active'] : $this->workGroups['previous'];
            if ($choices->count() === 1) {
                $only = $choices->first();
                $job = $only instanceof Project ? $only : null;
                $lead = $job === null ? $only : $this->leads->find($job->lead_id);
            }
        }

        return ['lead' => $lead, 'job' => $job];
    }

    /** @return array{stage: string, action: string, owner: string, detail: string, url: ?string}|null */
    #[Computed]
    public function nextStep(): ?array
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        $visit = $this->requestedVisit;
        if ($job !== null) {
            if ($visit === null && $lead !== null && ! $job->isCancelled() && ! $job->hasHandoff()
                && $job->production_state === ProjectProductionState::NewFromSales) {
                $visit = $this->handoffVisit;
            }
            if ($lead !== null && $visit?->rest_of_report_due && Auth::user()->can('closeOutAppointment', [$lead, $visit])) {
                return LeadJourneyStep::reportForVisit($lead, $visit, Auth::user());
            }
            if (! $this->isActiveWork($job)) {
                return null;
            }

            return JobJourneyStep::for($job, Auth::user());
        }

        if ($lead === null || ($this->separateInquiries->contains($lead) && ! $this->isActiveWork($lead))) {
            return null;
        }

        if ($visit !== null) {
            if (($visitStep = LeadJourneyStep::forVisit($lead, $visit, Auth::user())) !== null) {
                return $visitStep;
            }
            if (VisitContext::reportIsDue($lead, $visit)) {
                return LeadJourneyStep::reportForVisit($lead, $visit, Auth::user());
            }

            if (($lead->status === LeadStatus::Sold && $this->visitJobs->isEmpty())
                || ! $visit->is($lead->standingAppointment() ?? $lead->appointments()->first())) {
                return null;
            }
        }

        return LeadJourneyStep::for($lead, Auth::user());
    }

    #[Computed]
    public function handoffVisit(): ?Appointment
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        if ($lead === null) {
            return null;
        }
        if ($this->requestedVisit !== null) {
            return $this->requestedVisit;
        }
        if ($job !== null) {
            return $job->proposal->agreement?->visibleSigningVisit($lead, Auth::user());
        }

        return $lead->appointments()->standing()->where('account_id', $this->account->id)
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())->first();
    }

    private function jobStage(Project $job): ?string
    {
        return match (true) {
            $job->isCancelled() => null,
            in_array($job->production_state, [ProjectProductionState::WorkComplete, ProjectProductionState::SignedOff], true) => 'completion',
            $job->awaiting_deposit || ($job->production_state === ProjectProductionState::NewFromSales && ! $job->handoff_exists) => 'handoff',
            default => 'production',
        };
    }

    #[Computed]
    public function currentStage(): ?string
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        if ($job !== null) {
            return $this->jobStage($job);
        }

        if ($lead === null || in_array($lead->status, [LeadStatus::Lost, LeadStatus::Disqualified], true)) {
            return null;
        }

        return $this->nextStep['stage'] ?? ($this->requestedVisit !== null ? 'appointment' : ($lead->status === LeadStatus::Sold ? 'handoff' : null));
    }

    #[Computed]
    public function contact(): ?Contact
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        $contact = $job->contact ?? $lead?->contact;
        if ($contact !== null && ! $contact->isArchived()) {
            return $contact;
        }

        if (! Auth::user()->can('view', $this->account)) {
            return null;
        }

        return $this->account->contactLinks()->where('is_primary', true)->whereNull('archived_at')
            ->whereHas('contact', fn ($query) => $query->whereNull('archived_at'))->with('contact')->first()?->contact;
    }

    #[On('lead-appointment-changed')]
    #[On('lead-changed')]
    #[On('project-completion-changed')]
    #[On('project-work-changed')]
    #[On('project-readiness-changed')]
    #[On('project-colors-changed')]
    #[On('project-payments-changed')]
    #[On('project-job-costing-changed')]
    public function refreshJourney(): void
    {
        $this->authorize('viewJourney', $this->account);
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-5" data-test="customer-journey">
    @php
        ['lead' => $lead, 'job' => $job] = $this->selection;
        $current = $this->currentStage;
        $viewing = $stage ?? $current ?? ($job !== null ? 'production' : ($lead?->status === LeadStatus::Lost ? 'estimate' : 'lead'));
        $visit = $this->requestedVisit;
        $relatedJobs = $lead !== null ? ($visit === null ? $this->jobs : $this->visitJobs)->where('lead_id', $lead->id) : collect();
        $choices = $this->jobs->count() + $this->separateInquiries->count();
        $context = array_filter(['account' => $account, 'lead' => $lead?->id, 'project' => $job?->id, 'appointment' => $appointmentId, ...$queueContext]);
        $next = $this->nextStep;
        $paymentStep = str_contains($next['url'] ?? '', 'panel=payments');
        $paymentContext = array_filter(['appointment' => $appointmentId, 'stage' => $stage, ...$queueContext]);
        $ownHandoff = $job !== null && ! $job->handoff_exists && $job->salesperson_id === Auth::id()
            && $job->production_state === ProjectProductionState::NewFromSales && Auth::user()->can('completeHandoff', $job);
        $stages = $lead === null ? array_slice($this::STAGES, 3, preserve_keys: true) : $this::STAGES;
        $queueLink = ProjectQueueReturn::link(ProjectQueueReturn::parameters($queueContext, Auth::user()));
        $contact = $this->contact;
        $phone = $contact?->displayPhone() ?? $lead?->displayPhone();
        $email = $contact?->email ?? $lead?->inquiry_email;
    @endphp

    @if ($queueLink)
        <div><flux:link :href="$queueLink['url']" wire:navigate class="text-sm">&larr; {{ $queueLink['label'] }}</flux:link></div>
    @endif
    <header class="flex flex-wrap items-start justify-between gap-4">
        <div class="min-w-0">
            <flux:heading level="1" size="xl">{{ $account->display_name }}</flux:heading>
            @if ($contact?->fullName() && $contact->fullName() !== $account->display_name)
                <flux:text>{{ $contact->fullName() }}</flux:text>
            @endif
            <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                @if ($phone)
                    <a href="tel:{{ $contact?->phone_normalized ?? $contact?->phone ?? $lead?->inquiry_phone_normalized ?? $lead?->inquiry_phone }}" class="text-wall-teal underline">{{ $phone }}</a>
                @endif
                @if ($email)
                    <a href="mailto:{{ $email }}" class="break-all text-wall-teal underline">{{ $email }}</a>
                @endif
            </div>
        </div>

        @can('view', $account)
            <div class="flex flex-wrap gap-2">
                @if (! $account->isArchived() && Auth::user()->can('create', Lead::class))
                    <flux:button size="sm" :href="route('leads.create', ['customer' => $account->id])" wire:navigate>{{ __('Start a new inquiry') }}</flux:button>
                @endif
                <flux:button size="sm" :href="route('customers.show', [...$context, 'stage' => $viewing])" wire:navigate>{{ __('Customer details') }}</flux:button>
                <flux:button size="sm" :href="route('customers.workspace', [...$context, 'stage' => $viewing, 'from' => 'journey'])" wire:navigate>{{ __('Activity & notes') }}</flux:button>
            </div>
        @endcan
    </header>

    @if ($choices > 1)
        @if ($lead !== null || $job !== null)
            <details wire:key="switch-work-{{ $job?->id ?? 'lead-'.$lead->id }}" class="group">
                <summary class="cursor-pointer py-2 text-sm font-semibold text-wall-teal underline underline-offset-2">{{ __('Switch inquiry or job (:count)', ['count' => $choices]) }}</summary>
        @endif
        <nav aria-labelledby="customer-work-heading" data-test="customer-work-switcher" class="space-y-3 rounded-xl border border-zinc-200 bg-card p-4 sm:p-5">
            <flux:heading level="2" id="customer-work-heading">{{ $lead === null && $job === null ? __('Choose an inquiry or job') : __('Inquiries and jobs') }}</flux:heading>
            @foreach ($this->workGroups as $group => $items)
                @continue($items->isEmpty())
                @if ($group === 'previous')
                    <details @if ($items->count() <= 2 || $this->workGroups['active']->isEmpty() || $items->contains(fn ($item) => $item->is($job ?? $lead))) open @endif>
                        <summary class="cursor-pointer text-sm font-semibold text-ink">{{ __('Previous work') }} ({{ $items->count() }})</summary>
                @else
                    <section><h3 class="text-sm font-semibold text-ink">{{ __('Active work') }}</h3>
                @endif
                    <ul class="mt-2 grid gap-2 sm:grid-cols-2" data-test="customer-work-{{ $group }}">
                        @foreach ($items as $item)
                            @php
                                $isJob = $item instanceof Project;
                                $key = $isJob ? 'project' : 'lead';
                                $selected = $isJob ? $job?->is($item) : $job === null && $lead?->is($item);
                                $title = $isJob ? $item->title : ($item->primaryService()?->name ?? __('Service inquiry'));
                                $state = $isJob ? match (true) {
                                    $item->isCancelled() => __('Cancelled sale'),
                                    $group === 'previous' => __('Financially closed'),
                                    default => __($item->production_state->label()),
                                } : __($item->status->label());
                            @endphp
                            <li wire:key="choose-{{ $key }}-{{ $item->id }}">
                                <a wire:navigate href="{{ route('customers.journey', ['account' => $account, $key => $item->id, ...$queueContext]) }}"
                                    data-test="work-{{ $key }}-{{ $item->id }}" @if ($selected) aria-current="true" @endif
                                    @class(['flex h-full flex-col gap-1 rounded-lg border p-3 text-sm focus-visible:outline-2 focus-visible:outline-wall-teal', 'border-wall-teal bg-zinc-50' => $selected, 'border-zinc-200 hover:border-wall-teal' => ! $selected])>
                                    <span class="flex flex-wrap items-baseline justify-between gap-1">
                                        <span class="font-semibold text-ink">{{ $title }}</span>
                                        @if ($selected)<span class="text-xs font-semibold text-wall-teal">{{ __('Selected') }}</span>@endif
                                    </span>
                                    <span class="text-zinc-700">@if ($isJob && $group === 'active'){{ __($this::STAGES[$this->jobStage($item)]) }} · @endif{{ $state }} · {{ $item->location?->name ?? __('Unrouted') }}@if ($item->property) · {{ $item->property->summary() }}@endif</span>
                                    <span class="text-zinc-600">{{ $isJob ? __('Job #:number', ['number' => $item->id]) : __('Inquiry #:number', ['number' => $item->id]) }}@if ($isJob && $item->services->isNotEmpty()) · {{ $item->services->pluck('name')->join(', ') }}@endif · <x-local-time :at="$isJob ? $item->sold_at : $item->received_at" /></span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @if ($group === 'previous')</details>@else</section>@endif
            @endforeach
        </nav>
        @if ($lead !== null || $job !== null)
            </details>
        @endif
    @endif

    @if ($lead !== null || $job !== null)
        <div class="rounded-xl border border-zinc-200 bg-card p-4 wrap-anywhere sm:p-5" data-test="selected-customer-work">
            <p class="mb-1 text-sm font-semibold text-wall-teal tabular-nums" data-test="selected-work-number">
                {{ $job === null ? __('Inquiry #:number', ['number' => $lead->id]) : __('Job #:number', ['number' => $job->id]) }}
                @if ($job?->awaiting_deposit && ! $job->isCancelled())
                    · {{ $job->handoff_exists ? __('Handoff complete') : __('Handoff pending') }}
                    · {{ __('Deposit pending') }}
                @elseif ($current !== null)
                    · {{ __($this::STAGES[$current]) }}
                @endif
            </p>
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <flux:heading level="2">{{ $job?->title ?? $lead?->primaryService()?->name ?? __('Service inquiry') }}</flux:heading>
                <flux:text size="sm">{{ $job?->location->name ?? $lead?->location?->name ?? __('Unrouted') }} @if ($property = $job?->property ?? $lead?->property) · {{ $property->summary() }} @endif</flux:text>
            </div>
            @if ($visit !== null)
                <flux:text size="sm">{{ __('Visit') }} · {{ $visit->starts_at->copy()->timezone($visit->timezone)->format('M j, Y g:i A T') }} · {{ $visit->salesperson_name }}</flux:text>
            @endif
            @if ($next)
                <section aria-label="{{ __('Next step') }}" data-test="journey-next-step" class="mt-4 rounded-lg border-s-4 border-wall-teal bg-zinc-50 p-4">
                    <div class="flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between" @if ($ownHandoff) data-test="handoff-prompt" role="status" @endif>
                        <div class="min-w-0 space-y-1">
                            <p class="text-sm font-semibold text-wall-teal">{{ __('Next step') }} · {{ $paymentStep ? __('Payments') : __($this::STAGES[$next['stage']]) }}</p>
                            @if (! $next['url'] || ($paymentsOpen && $paymentStep))
                                <flux:heading level="3">{{ $next['action'] }}</flux:heading>
                            @endif
                            <p class="text-sm font-semibold text-ink">{{ __('Owner') }} · {{ $next['owner'] }}</p>
                            @if ($ownHandoff)
                                <p class="text-sm text-zinc-700">{{ __('This job is waiting for your handoff.') }}</p>
                            @endif
                            <flux:text size="sm">{{ $next['detail'] }}</flux:text>
                        </div>
                        @if (! $paymentsOpen && $viewing === 'handoff' && $job !== null && Auth::user()->can('take', $job))
                            <flux:button variant="primary" href="#production-handoff-review">{{ __('Review handoff') }}</flux:button>
                        @elseif ($next['url'] && ! ($paymentsOpen && $paymentStep))
                            @php
                                $prepareHandoff = $ownHandoff && $next['stage'] === 'handoff' && ! $paymentStep;
                                $destination = $prepareHandoff ? route('projects.handoff', $job) : $next['url'];
                            @endphp
                            <flux:button :variant="$paymentsOpen ? 'outline' : 'primary'" class="max-w-full h-auto! min-h-10 whitespace-normal! py-2 wrap-anywhere" :href="ProjectQueueReturn::carry($destination, $paymentStep ? $paymentContext : $queueContext)" wire:navigate>
                                {{ $prepareHandoff && $job->handoff_draft_saved_at !== null ? __('Resume sales handoff') : $next['action'] }}
                            </flux:button>
                        @endif
                    </div>
                </section>
            @else
                <p data-test="journey-previous-work" class="mt-3 text-sm text-zinc-700">{{ __('Previous work') }} · {{ $job === null ? __(($visit?->state ?? $lead->status)->label()) : ($job->isCancelled() ? __('Cancelled sale') : __('Financially closed')) }} · {{ __('No next step') }}</p>
            @endif
            <nav aria-label="{{ __('Work records') }}" class="mt-3 flex flex-wrap items-center gap-x-5 text-sm font-semibold text-wall-teal">
                @if ($lead !== null)
                    <a class="py-2 underline underline-offset-2" href="{{ ! $paymentsOpen && in_array($viewing, ['lead', 'appointment'], true) ? '#discovery' : route('customers.journey', [...$context, 'stage' => 'lead']).'#discovery' }}">{{ __('Discovery') }}</a>
                    <a class="py-2 underline underline-offset-2" href="{{ ! $paymentsOpen && $viewing === 'estimate' ? '#estimates' : route('customers.journey', [...$context, 'stage' => 'estimate']).'#estimates' }}">{{ __('Estimates') }}</a>
                    @if ($job?->proposal->agreement !== null)
                        <a class="py-2 underline underline-offset-2" href="{{ route('leads.agreement', [$lead, $job->proposal->agreement]) }}" wire:navigate data-test="journey-agreement">{{ __('Signed agreement') }}</a>
                    @endif
                    <a class="py-2 underline underline-offset-2" href="{{ route('leads.show', $lead) }}#contact-attempts">{{ __('Contact history') }}</a>
                @endif
                @if ($job !== null)
                    @if ($paymentsOpen)
                        <span class="py-2 font-bold text-ink" aria-current="page">{{ __('Payments') }}</span>
                        <a class="py-2 underline underline-offset-2" href="{{ route('customers.journey', [...$context, 'stage' => $stage]) }}" wire:navigate>{{ __('Return to :stage', ['stage' => __($this::STAGES[$viewing])]) }}</a>
                    @else
                        <a class="py-2 underline underline-offset-2" href="{{ JobJourneyStep::paymentsUrl($job, context: $paymentContext) }}" wire:navigate>{{ __('Payments') }}</a>
                    @endif
                @endif
            </nav>
            <nav aria-label="{{ __('Job stages') }}" class="mt-4">
                <ol class="grid grid-cols-3 gap-y-2 sm:flex">
                    @foreach ($stages as $key => $label)
                        <li wire:key="stage-{{ $key }}" class="relative flex justify-center sm:flex-1">
                            @unless ($loop->last)
                                <span aria-hidden="true" @class(['absolute start-1/2 top-[0.68rem] h-0.5 w-full bg-zinc-300', 'max-sm:hidden' => $loop->iteration % 3 === 0])></span>
                            @endunless
                            <a href="{{ route('customers.journey', [...$context, 'stage' => $key]) }}" wire:navigate
                                @if (! $paymentsOpen && $viewing === $key) aria-current="page" @endif
                                @class(['relative flex min-h-11 flex-col items-center gap-1 rounded-sm px-1 text-center text-sm focus-visible:outline-2 focus-visible:outline-wall-teal', 'font-bold text-ink underline underline-offset-4' => ! $paymentsOpen && $viewing === $key, 'text-zinc-700' => $paymentsOpen || $viewing !== $key])>
                                <span aria-hidden="true" @class(['size-6 shrink-0 rounded-full border-2', 'border-ink bg-banana' => $current === $key, 'border-zinc-400 bg-card' => $current !== $key])></span>
                                <span>{{ __($label) }} @if ($current === $key)<span class="block text-xs font-normal text-ink">{{ __('Current stage') }}</span>@endif</span>
                            </a>
                        </li>
                    @endforeach
                </ol>
            </nav>
        </div>

        @if ($paymentsOpen && $job !== null)
            <div id="project-step-payments" class="scroll-mt-24 sm:scroll-mt-64">
                <livewire:pages::projects.payments :project="$job" :journey-account-id="$account->id" :queue-context="$queueContext" :key="'journey-payments-'.$job->id" />
            </div>
        @elseif ($viewing === 'lead' && $lead !== null)
            <div class="flex flex-col items-start gap-3 rounded-xl border border-zinc-200 bg-card p-5">
                <flux:heading level="2">{{ __('Lead details') }}</flux:heading>
                <flux:text>{{ __('Received') }} <x-local-time :at="$lead->received_at" /> · {{ $lead->assignee?->name ?? __('Unassigned') }}</flux:text>
                @if ($lead->inquiry_message)<flux:text class="whitespace-pre-line">{{ $lead->inquiry_message }}</flux:text>@endif
                <flux:button :href="route('leads.show', $lead)" wire:navigate>{{ __('Open lead') }}</flux:button>
            </div>
            <livewire:pages::leads.discovery :lead="$lead" :journey-account-id="$account->id" :key="'journey-discovery-'.$lead->id" />
        @elseif ($viewing === 'appointment' && $lead !== null)
            <livewire:pages::leads.appointment :lead="$lead" :journey-account-id="$account->id" :journey-appointment-id="$appointmentId" :key="'journey-appointment-'.$lead->id.'-'.$appointmentId" />
            <livewire:pages::leads.discovery :lead="$lead" :journey-account-id="$account->id" :key="'journey-discovery-'.$lead->id" />
        @elseif ($viewing === 'estimate' && $lead !== null)
            <livewire:pages::leads.proposals :lead="$lead" :journey-account-id="$account->id" :journey-appointment-id="$appointmentId" :key="'journey-estimates-'.$lead->id.'-'.$appointmentId" />
        @elseif (in_array($viewing, ['lead', 'appointment', 'estimate'], true))
            <flux:text>{{ __('You can open the production job. Sales records are restricted to the sales and contact teams.') }}</flux:text>
        @elseif ($job === null)
            @if ($relatedJobs->isNotEmpty())
                <div class="flex flex-col items-start gap-2">
                    <flux:heading level="2">{{ __('Choose the job for this stage') }}</flux:heading>
                    @foreach ($relatedJobs as $choice)
                        <flux:link wire:key="stage-job-{{ $choice->id }}" :href="route('customers.journey', ['account' => $account, 'project' => $choice->id, 'stage' => $viewing, 'appointment' => $appointmentId, ...$queueContext])" wire:navigate>{{ $choice->title }}{{ $choice->isCancelled() ? __(' (cancelled sale)') : '' }}</flux:link>
                    @endforeach
                </div>
            @elseif ($viewing === 'handoff' && $lead !== null && $lead->status !== LeadStatus::Sold)
                <x-project.handoff-owners :lead="$lead" :job="null" :visit="$this->handoffVisit" :queue="$queueContext" />
            @else
                <flux:text>{{ $visit !== null ? __('No job is linked to this visit.') : ($lead?->status === LeadStatus::Sold ? __('This sale is recorded. No production job is available to open here.') : __('This stage begins when a sale creates a job.')) }}</flux:text>
            @endif
        @elseif ($job->isCancelled())
            <div class="flex flex-col items-start gap-3 rounded-xl border border-zinc-200 bg-card p-5">
                <flux:text>{{ __('This sale was cancelled. Its job record is kept for reference.') }}</flux:text>
                <flux:button :href="route('projects.show', $job)" wire:navigate>{{ __('View cancelled job') }}</flux:button>
            </div>
        @elseif ($viewing === 'handoff')
            <x-project.handoff-owners :lead="$lead" :job="$job" :visit="$this->handoffVisit" :queue="$queueContext" :payment-context="$paymentContext" />
            <div id="journey-handoff" class="flex scroll-mt-20 flex-col gap-4">
            @if ($job->handoff !== null && (Auth::user()->hasPermissionAt(Permission::ProductionAccess, $job->location) || Auth::user()->cannot('completeHandoff', $job)))
                <livewire:pages::projects.handoff-review :project="$job" :account-id="$account->id" :queue-context="$queueContext" :key="'handoff-review-'.$job->id" />
            @elseif (Auth::user()->can('completeHandoff', $job))
                <livewire:pages::projects.handoff :project="$job" :queue-context="$queueContext" :journey-account-id="$account->id" :key="'journey-handoff-'.$job->id" />
            @else
                <div class="flex flex-col items-start gap-3 rounded-xl border border-zinc-200 bg-card p-5">
                    <flux:heading level="2">{{ __('Sales handoff') }}</flux:heading>
                    <flux:text>{{ __('Waiting for :salesperson to complete the handoff.', ['salesperson' => $job->salesperson_name ?? __('Sales')]) }}</flux:text>
                </div>
            @endif
            </div>
        @elseif ($viewing === 'production')
            @if ($job->awaiting_deposit || ($job->production_state === ProjectProductionState::NewFromSales && ! $job->hasHandoff()))
                <div class="flex flex-col items-start gap-2 rounded-xl border border-zinc-200 bg-card p-5">
                    <flux:heading level="2">{{ __('Before Production can take this job') }}</flux:heading>
                    @unless ($job->hasHandoff())
                        <flux:link :href="route('customers.journey', [...$context, 'stage' => 'handoff'])" wire:navigate>{{ __('Review the outstanding sales handoff') }}</flux:link>
                    @endunless
                    @if ($job->awaiting_deposit)
                        @can('recordPayments', $job)
                            <flux:link :href="JobJourneyStep::paymentsUrl($job, context: $paymentContext)" wire:navigate>{{ __('Check the outstanding deposit') }}</flux:link>
                        @else
                            <flux:text>{{ __('Production is waiting for the deposit to be collected or waived.') }}</flux:text>
                        @endcan
                    @endif
                </div>
            @else
                <livewire:pages::projects.show :project="$job" :journey-mode="true" :journey-account-id="$account->id" :key="'journey-production-'.$job->id" />
            @endif
        @elseif ($job->production_manager_id !== null && in_array($job->production_state, [ProjectProductionState::WorkComplete, ProjectProductionState::SignedOff], true))
            <livewire:pages::projects.completion :project="$job" :journey-account-id="$account->id" :key="'journey-completion-'.$job->id" />
        @else
            <div class="flex flex-col items-start gap-2 rounded-xl border border-zinc-200 bg-card p-5">
                <flux:text>{{ __('The walkthrough and signoff open when all work is finished and the job has a Production Manager.') }}</flux:text>
                <flux:link :href="route('customers.journey', [...$context, 'stage' => 'production'])" wire:navigate>{{ __('Go to production') }}</flux:link>
            </div>
        @endif
    @elseif ($choices === 0)
        <flux:text>{{ __('No inquiries or jobs are available for this customer yet.') }}</flux:text>
    @endif
</section>
