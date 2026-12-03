<?php

use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\Project;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\ProjectQueueReturn;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Customer journey')] class extends Component {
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
            ->with(['location', 'property'])->orderByDesc('sold_at')->orderByDesc('id')->get();
    }

    /** @return Collection<int, Lead> */
    #[Computed]
    public function separateInquiries(): Collection
    {
        // A corrected sale remains a historical job. Its reopened inquiry also remains selectable.
        return $this->leads->whereNotIn('id', $this->jobs->whereNull('cancelled_at')->pluck('lead_id'))->values();
    }

    /** @return array{lead: ?Lead, job: ?Project} */
    #[Computed]
    public function selection(): array
    {
        $lead = $this->leadId === null ? null : $this->leads->find($this->leadId);
        $job = $this->projectId === null ? null : $this->jobs->find($this->projectId);
        abort_if(($this->leadId !== null && $lead === null) || ($this->projectId !== null && $job === null), 404);

        if ($job !== null) {
            abort_if($lead !== null && $job->lead_id !== $lead->id, 404);
            $lead ??= $this->leads->find($job->lead_id);
        } elseif ($lead !== null) {
            $related = $this->jobs->where('lead_id', $lead->id)->whereNull('cancelled_at');
            $job = $related->count() === 1 ? $related->first() : null;
        } elseif ($this->jobs->count() + $this->separateInquiries->count() === 1) {
            $job = $this->jobs->first();
            $lead = $job === null ? $this->separateInquiries->first() : $this->leads->find($job->lead_id);
        }

        if ($this->appointmentId !== null) {
            abort_unless($lead !== null && $lead->appointments()->whereKey($this->appointmentId)
                ->where('account_id', $this->account->id)
                ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())
                ->exists(), 404);
        }

        return ['lead' => $lead, 'job' => $job];
    }

    /** @return array{stage: string, action: string, owner: string, detail: string, url: ?string}|null */
    #[Computed]
    public function nextStep(): ?array
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        if ($job !== null) {
            if ($lead !== null && ! $job->isCancelled() && ! $job->hasHandoff()
                && $job->production_state === ProjectProductionState::NewFromSales) {
                $visit = $this->handoffVisit;
                if ($visit?->rest_of_report_due
                    && Auth::user()->can('closeOutAppointment', [$lead, $visit])) {
                    return ['stage' => 'appointment', 'action' => __('Finish the visit report'), 'owner' => $visit->salesperson_name,
                        'detail' => __('The signed option is recorded. Add any other estimates and visit notes before handing over.'),
                        'url' => route('leads.report', [$lead, $visit])];
                }
            }

            return JobJourneyStep::for($job, Auth::user());
        }

        return $lead === null ? null : LeadJourneyStep::for($lead, Auth::user());
    }

    #[Computed]
    public function handoffVisit(): ?Appointment
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        if ($lead === null) {
            return null;
        }
        if ($job !== null) {
            return $job->proposal->agreement?->visibleSigningVisit($lead, Auth::user());
        }

        return $lead->appointments()->where('account_id', $this->account->id)
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())
            ->when($this->appointmentId !== null, fn ($query) => $query->whereKey($this->appointmentId), fn ($query) => $query->standing())
            ->first();
    }

    #[Computed]
    public function currentStage(): ?string
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        if ($job !== null) {
            return match (true) {
                $job->isCancelled() => null,
                in_array($job->production_state, [ProjectProductionState::WorkComplete, ProjectProductionState::SignedOff], true) => 'completion',
                $job->awaiting_deposit || ($job->production_state === ProjectProductionState::NewFromSales && ! $job->hasHandoff()) => 'handoff',
                default => 'production',
            };
        }

        if ($lead === null || in_array($lead->status, [LeadStatus::Lost, LeadStatus::Disqualified], true)) {
            return null;
        }

        return $this->nextStep['stage'];
    }

    #[Computed]
    public function contact(): ?Contact
    {
        ['lead' => $lead, 'job' => $job] = $this->selection;
        $contact = $job?->contact ?? $lead?->contact;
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
        $relatedJobs = $lead !== null ? $this->jobs->where('lead_id', $lead->id) : collect();
        $choices = $this->jobs->count() + $this->separateInquiries->count();
        $context = array_filter(['account' => $account, 'lead' => $lead?->id, 'project' => $job?->id, 'appointment' => $appointmentId, ...$queueContext]);
        $next = $this->nextStep;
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
        <details @if ($lead === null && $job === null) open @endif class="rounded-xl border border-zinc-200 bg-card p-4">
            <summary class="cursor-pointer font-semibold text-ink">{{ __('Choose an inquiry or job') }}</summary>
            <ul class="mt-3 divide-y divide-zinc-200">
                @foreach ($this->separateInquiries as $inquiry)
                    <li wire:key="choose-lead-{{ $inquiry->id }}" class="py-2">
                        <flux:link :href="route('customers.journey', ['account' => $account, 'lead' => $inquiry->id, ...$queueContext])" wire:navigate>
                            {{ __('Inquiry #:number', ['number' => $inquiry->id]) }} · {{ $inquiry->primaryService()?->name ?? __('Inquiry') }} · {{ $inquiry->location?->name ?? __('Unrouted') }}
                        </flux:link>
                        <flux:text size="sm"><x-local-time :at="$inquiry->received_at" /> · {{ __($inquiry->status->label()) }}@if ($inquiry->property) · {{ $inquiry->property->summary() }}@endif</flux:text>
                    </li>
                @endforeach
                @foreach ($this->jobs as $choice)
                    <li wire:key="choose-job-{{ $choice->id }}" class="py-2">
                        <flux:link :href="route('customers.journey', ['account' => $account, 'project' => $choice->id, ...$queueContext])" wire:navigate>{{ $choice->title }}</flux:link>
                        <flux:text size="sm">{{ $choice->location->name }} · {{ $choice->property->summary() }} · <x-local-time :at="$choice->sold_at" /> · {{ $choice->isCancelled() ? __('Cancelled sale') : __($choice->production_state->label()) }}</flux:text>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if ($lead !== null || $job !== null)
        <div class="rounded-xl border border-zinc-200 bg-card p-4 sm:p-5">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <flux:heading level="2">{{ $job?->title ?? $lead?->primaryService()?->name ?? __('Inquiry') }}</flux:heading>
                <flux:text size="sm">{{ $job?->location->name ?? $lead?->location?->name ?? __('Unrouted') }} @if ($property = $job?->property ?? $lead?->property) · {{ $property->summary() }} @endif</flux:text>
            </div>
            @if ($next)
                <section aria-label="{{ __('Next step') }}" data-test="journey-next-step" class="mt-4 flex flex-col items-start gap-3 rounded-lg border-s-4 border-wall-teal bg-zinc-50 p-4 sm:flex-row sm:items-center sm:justify-between">
                    <div class="min-w-0 space-y-1">
                        <p class="text-sm font-semibold text-wall-teal">{{ __('Next step') }} · {{ __($this::STAGES[$next['stage']]) }}</p>
                        @unless ($next['url'])
                            <flux:heading level="3">{{ $next['action'] }}</flux:heading>
                        @endunless
                        <p class="text-sm font-semibold text-ink">{{ __('Owner') }} · {{ $next['owner'] }}</p>
                        <flux:text size="sm">{{ $next['detail'] }}</flux:text>
                    </div>
                    @if ($next['url'])
                        <flux:button variant="primary" :href="ProjectQueueReturn::carry($next['url'], $queueContext)" wire:navigate>{{ $next['action'] }}</flux:button>
                    @endif
                </section>
            @endif
            <nav aria-label="{{ __('Job stages') }}" class="mt-4">
                <ol class="flex flex-col sm:flex-row">
                    @foreach ($this::STAGES as $key => $label)
                        <li wire:key="stage-{{ $key }}" class="relative flex sm:flex-1 sm:justify-center">
                            @unless ($loop->last)
                                <span aria-hidden="true" class="absolute start-[0.68rem] top-4 h-full w-0.5 bg-zinc-300 sm:start-1/2 sm:top-[0.68rem] sm:h-0.5 sm:w-full"></span>
                            @endunless
                            <a href="{{ route('customers.journey', [...$context, 'stage' => $key]) }}" wire:navigate
                                @if ($viewing === $key) aria-current="page" @endif
                                @class(['relative flex min-h-11 items-center gap-3 rounded-sm py-1 text-sm focus-visible:outline-2 focus-visible:outline-wall-teal sm:flex-col sm:gap-1 sm:px-1 sm:py-0 sm:text-center', 'font-bold text-ink underline underline-offset-4' => $viewing === $key, 'text-zinc-700' => $viewing !== $key])>
                                <span aria-hidden="true" @class(['size-6 shrink-0 rounded-full border-2', 'border-ink bg-banana' => $current === $key, 'border-zinc-400 bg-card' => $current !== $key])></span>
                                <span>{{ __($label) }} @if ($current === $key)<span class="block text-xs font-normal text-ink">{{ __('Current stage') }}</span>@endif</span>
                            </a>
                        </li>
                    @endforeach
                </ol>
            </nav>
        </div>

        @if ($viewing === 'lead' && $lead !== null)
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
                        <flux:link wire:key="stage-job-{{ $choice->id }}" :href="route('customers.journey', ['account' => $account, 'project' => $choice->id, 'stage' => $viewing, ...$queueContext])" wire:navigate>{{ $choice->title }}{{ $choice->isCancelled() ? __(' (cancelled sale)') : '' }}</flux:link>
                    @endforeach
                </div>
            @elseif ($viewing === 'handoff' && $lead !== null && $lead->status !== LeadStatus::Sold)
                <x-project.handoff-owners :lead="$lead" :job="null" :visit="$this->handoffVisit" :queue="$queueContext" />
            @else
                <flux:text>{{ $lead?->status === LeadStatus::Sold ? __('This sale is recorded. No production job is available to open here.') : __('This stage begins when a sale creates a job.') }}</flux:text>
            @endif
        @elseif ($job->isCancelled())
            <div class="flex flex-col items-start gap-3 rounded-xl border border-zinc-200 bg-card p-5">
                <flux:text>{{ __('This sale was cancelled. Its job record is kept for reference.') }}</flux:text>
                <flux:button :href="route('projects.show', $job)" wire:navigate>{{ __('View cancelled job') }}</flux:button>
            </div>
        @elseif ($viewing === 'handoff')
            <x-project.handoff-owners :lead="$lead" :job="$job" :visit="$this->handoffVisit" :queue="$queueContext" />
            <div id="journey-handoff" class="flex scroll-mt-20 flex-col gap-4">
            @can('completeHandoff', $job)
                <livewire:pages::projects.handoff :project="$job" :journey-account-id="$account->id" :key="'journey-handoff-'.$job->id" />
            @else
                <div class="flex flex-col items-start gap-3 rounded-xl border border-zinc-200 bg-card p-5">
                    <flux:heading level="2">{{ __('Sales handoff') }}</flux:heading>
                    @if ($job->handoff !== null)
                        <dl class="grid gap-3 sm:grid-cols-2">
                            @foreach ([__('Included scope') => $job->handoff->included_scope, __('Exclusions') => $job->handoff->exclusions, __('Customer priorities') => $job->handoff->customer_priorities, __('Access') => $job->handoff->access] as $label => $answer)
                                <div><dt class="font-medium text-zinc-600">{{ $label }}</dt><dd class="whitespace-pre-line text-ink">{{ $answer }}</dd></div>
                            @endforeach
                        </dl>
                        <flux:link :href="route('projects.show', $job).'#project-step-handoff'" wire:navigate>{{ __('All handoff answers') }}</flux:link>
                    @else
                        <flux:text>{{ __('Waiting for :salesperson to complete the handoff.', ['salesperson' => $job->salesperson_name ?? __('Sales')]) }}</flux:text>
                    @endif
                </div>
            @endcan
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
                            <flux:link :href="route('projects.show', ['project' => $job, ...$queueContext]).'#project-step-payments'" wire:navigate>{{ __('Check the outstanding deposit') }}</flux:link>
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
