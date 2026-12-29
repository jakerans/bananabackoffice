<?php

use App\Actions\Notes\AddNote;
use App\Enums\LeadStatus;
use App\Enums\Permission;
use App\Enums\ProjectProductionState;
use App\Models\Account;
use App\Models\Appointment;
use App\Models\Attachment;
use App\Models\Contact;
use App\Models\Estimate;
use App\Models\Lead;
use App\Models\Note;
use App\Models\Project;
use App\Models\ProjectJobCostingStep;
use App\Models\Proposal;
use App\Models\WarrantyCase;
use App\Models\WorkPackage;
use App\Support\Attachments\EstimateMedia;
use App\Support\Projects\Payments;
use App\Support\Customers\LeadJourneyStep;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\ProjectQueueReturn;
use App\Support\Sales\VisitContext;
use Flux\Flux;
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

    public const array PANELS = [
        'details' => 'Job details',
        'changes' => 'Change orders',
        'payments' => 'Payments',
        'adjustments' => 'Adjustments',
        'costing' => 'Job costing',
        'ambassador' => 'Brand Ambassador',
        'warranty' => 'Warranty',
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
    public ?string $panel = null;

    #[Locked]
    public ?int $caseId = null;

    #[Locked]
    public ?int $packageId = null;

    #[Locked]
    public bool $editingHandoff = false;

    #[Locked]
    public bool $limitedReview = false;

    #[Locked]
    public bool $reviewOnly = false;

    public string $noteBody = '';

    public ?int $visitOptionId = null;

    public function mount(?Account $account = null, ?Project $project = null, ?WorkPackage $workPackage = null, ?WarrantyCase $warrantyCase = null): void
    {
        $params = request()->query();
        $this->queueContext = ProjectQueueReturn::parameters($params, Auth::user());

        if ($project !== null) {
            $this->reviewOnly = request()->routeIs('projects.handoff-review');
            if ($this->reviewOnly || Auth::user()->cannot('viewOnJourney', [$project, $project->account_id])) {
                abort_unless($this->reviewOnly || request()->routeIs('projects.show'), 403);
                $this->limitedReview = true;
                $this->projectId = $project->id;

                return;
            }

            $account = $project->account;
            $this->projectId = $project->id;
            $this->editingHandoff = request()->routeIs('projects.handoff');
            $this->caseId = $warrantyCase?->id;
            $this->packageId = $workPackage?->id;
        } else {
            $this->leadId = $this->recordId($params['lead'] ?? null);
            $this->projectId = $this->recordId($params['project'] ?? null);
            $this->appointmentId = $this->recordId($params['appointment'] ?? null);
        }

        $this->authorize('viewJourney', $account);
        $this->account = $account;

        if ($this->editingHandoff) {
            $this->stage = 'handoff';
        } elseif ($this->caseId !== null) {
            $this->panel = 'warranty';
        } elseif ($this->packageId !== null) {
            $this->stage = 'production';
        } else {
            $this->selectSection($params, $project !== null);
        }
    }

    /** @param array<string, mixed> $params */
    private function selectSection(array $params, bool $jobLink): void
    {
        if (isset($params['stage'])) {
            abort_unless(is_string($params['stage']) && isset(self::STAGES[$params['stage']]), 404);
            $this->stage = $params['stage'];
        }

        if (isset($params['panel'])) {
            abort_unless($this->projectId !== null && is_string($params['panel']) && isset(self::PANELS[$params['panel']]), 404);
            $this->panel = $params['panel'];
        } elseif ($jobLink && $this->stage === null) {
            if (isset($params['start_inspection'])) {
                $this->stage = 'completion';
            } elseif (array_intersect(['work_order', 'assign_crew', 'review_scope', 'finish_package'], array_keys($params))) {
                $this->stage = 'production';
            } else {
                $this->panel = 'details';
            }
        }
    }

    public function hydrate(): void
    {
        if (! $this->limitedReview) {
            $this->authorize('viewJourney', $this->account);
        }
    }

    #[Computed]
    public function heldJob(): Project
    {
        abort_unless($this->limitedReview, 403);
        $job = Project::query()->with('location')->findOrFail($this->projectId);
        $this->authorize($this->reviewOnly ? 'reviewUnclaimedHandoff' : 'view', $job);

        return $job;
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

    #[Computed]
    public function workspaceVisit(): ?Appointment
    {
        if ($this->limitedReview || $this->panel !== null || $this->packageId !== null || $this->caseId !== null || ($this->stage ?? $this->currentStage) !== 'appointment') {
            return null;
        }

        ['lead' => $lead, 'job' => $job] = $this->selection;
        if ($lead === null || $job !== null) {
            return null;
        }

        return $this->requestedVisit ?? $lead->appointments()->standing()
            ->where('account_id', $this->account->id)
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())
            ->first();
    }

    /** @return Collection<int, Estimate> */
    #[Computed]
    public function visitEstimates(): Collection
    {
        $visit = $this->workspaceVisit;
        $lead = $this->selection['lead'];
        if ($visit === null || $lead === null) {
            return new Collection;
        }

        return VisitContext::estimatesForVisit($lead, $visit);
    }

    /**
     * Preview only files attached to the selected estimate option. Room
     * and line attachments stay with the work they describe in the editor.
     *
     * @return array{choices: array<int, string>, selected: int, files: Collection<int, Attachment>, more: bool, editable: bool, url: string}|null
     */
    #[Computed]
    public function visitMedia(): ?array
    {
        $visit = $this->workspaceVisit;
        $lead = $this->selection['lead'];
        if ($visit === null || $lead === null) {
            return null;
        }

        $choices = [];
        $options = [];
        foreach ($this->visitEstimates as $estimate) {
            $estimate->setRelation('lead', $lead);
            if (Auth::user()->cannot('view', $estimate)) {
                continue;
            }

            foreach ($estimate->options as $option) {
                $choices[$option->id] = __('Estimate #:number · :option', ['number' => $estimate->id, 'option' => $option->name]);
                $options[$option->id] = $option;
            }
        }

        if ($options === []) {
            return null;
        }

        $option = $options[$this->visitOptionId ?? array_key_first($options)] ?? abort(404);
        $estimate = $this->visitEstimates->findOrFail($option->estimate_id);
        $files = EstimateMedia::editor($option)->reorder('id', 'desc')->limit(5)->get();

        return [
            'choices' => $choices,
            'selected' => $option->id,
            'files' => $files->take(4),
            'more' => $files->count() > 4,
            'editable' => Auth::user()->can('update', $estimate),
            'url' => route('leads.estimate', [$lead, $estimate, 'appointment' => $visit->id, 'option' => $option->id]).'#estimate-photos',
        ];
    }

    /** @return Collection<int, Note> */
    #[Computed]
    public function visitNotes(): Collection
    {
        $lead = $this->selection['lead'];
        if ($this->workspaceVisit === null || $lead === null) {
            return new Collection;
        }

        return $lead->notes()->visible()->with('author')->latest()->orderByDesc('id')->limit(3)->get();
    }

    public function addVisitNote(int $visitId, AddNote $addNote): void
    {
        $visit = $this->workspaceVisit;
        abort_unless($visit !== null && $visit->id === $visitId, 404);
        $lead = $this->selection['lead'];
        abort_unless($lead !== null && $visit->lead_id === $lead->id, 404);
        $this->authorize('create', [Note::class, $lead]);
        $this->validate(['noteBody' => ['required', 'string', 'max:'.AddNote::MAX_LENGTH]], attributes: ['noteBody' => 'note']);

        $addNote->handle($lead, Auth::user(), $this->noteBody);
        $this->noteBody = '';
        unset($this->visitNotes);
        Flux::toast(variant: 'success', text: __('Note added.'));
    }

    #[On('lead-appointment-changed')]
    #[On('lead-changed')]
    #[On('project-completion-changed')]
    #[On('project-work-changed')]
    #[On('project-readiness-changed')]
    #[On('project-colors-changed')]
    #[On('project-payments-changed')]
    #[On('project-job-costing-changed')]
    #[On('project-details-changed')]
    #[On('project-warranty-changed')]
    public function refreshJourney(): void
    {
        $this->hydrate();
    }
}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-4 text-sm wrap-anywhere [&_ui-modal]:contents" data-test="customer-journey">
    @if ($limitedReview)
        @php
            $held = $this->heldJob;
        @endphp
        @if (Auth::user()->can('reviewUnclaimedHandoff', $held))
            <livewire:pages::projects.handoff-review :project="$held" :key="'held-handoff-'.$held->id" />
        @else
            <flux:heading level="1" size="xl">{{ $held->customerAndJobNumber() }}</flux:heading>
            <flux:text>{{ $held->title }}</flux:text>
            <flux:callout icon="clock" :heading="__('Waiting for Sales and Finance')" :text="__('Production can review the scope after the sales handoff and take the job after deposit clearance.')" />
        @endif
    @elseif ($packageId !== null)
        @php
            $job = $this->selection['job'];
            abort_unless($job !== null && Auth::user()->can('viewPayouts', $job), 403);
        @endphp
        <livewire:pages::projects.work-order :project="$job" :work-package="$job->workPackages()->findOrFail($packageId)" :journey-account-id="$account->id" :key="'journey-order-'.$packageId" />
    @else
    @php
        ['lead' => $lead, 'job' => $job] = $this->selection;
        $current = $this->currentStage;
        $viewing = $stage ?? $current ?? ($job !== null ? 'production' : ($lead?->status === LeadStatus::Lost ? 'estimate' : 'lead'));
        $visit = $this->requestedVisit;
        $relatedJobs = $lead !== null ? ($visit === null ? $this->jobs : $this->visitJobs)->where('lead_id', $lead->id) : collect();
        $choices = $this->jobs->count() + $this->separateInquiries->count();
        $context = array_filter(['account' => $account, 'lead' => $lead?->id, 'project' => $job?->id, 'appointment' => $appointmentId, ...$queueContext]);
        $next = $this->nextStep;
        $panels = $this::PANELS;
        if ($job && Auth::user()->cannot('viewPayouts', $job)) {
            unset($panels['costing']);
            abort_if($panel === 'costing', 403);
        }
        $nextPanel = collect(array_keys($panels))->first(fn ($name) => str_contains($next['url'] ?? '', 'panel='.$name));
        $paymentStep = $nextPanel === 'payments';
        $alreadyOpen = ($panel && $panel === $nextPanel) || ($caseId && ($next['url'] ?? null) === route('projects.warranty-case', [$job, $caseId]));
        $toolOpen = $panel !== null || $packageId !== null;
        $panelContext = array_filter(['appointment' => $appointmentId, 'stage' => $stage, ...$queueContext]);
        $ownHandoff = $job !== null && ! $job->handoff_exists && $job->salesperson_id === Auth::id()
            && $job->production_state === ProjectProductionState::NewFromSales && Auth::user()->can('completeHandoff', $job);
        $stages = $lead === null ? array_slice($this::STAGES, 3, preserve_keys: true) : $this::STAGES;
        $queueLink = ProjectQueueReturn::link(ProjectQueueReturn::parameters($queueContext, Auth::user()));
        $contact = $this->contact;
        $phone = $contact?->displayPhone() ?? $lead?->displayPhone();
        $email = $contact?->email ?? $lead?->inquiry_email;
        $workspaceVisit = $this->workspaceVisit;
        $estimateUrl = route('customers.journey', [...$context, 'appointment' => $workspaceVisit?->id ?? $appointmentId, 'stage' => 'estimate']).'#estimates';
        $reportUrl = $workspaceVisit && VisitContext::reportable($lead, $workspaceVisit->id, Auth::user())
            ? route('leads.report', [$lead, $workspaceVisit]) : null;
        $singleEstimate = $workspaceVisit && $this->visitEstimates->count() === 1 ? $this->visitEstimates->first() : null;
        $editorUrl = $singleEstimate && Auth::user()->can('update', $singleEstimate)
            ? route('leads.estimate', [$lead, $singleEstimate, 'appointment' => $workspaceVisit->id]) : null;
    @endphp

    @if ($queueLink && ! $editingHandoff)
        <div><flux:link :href="$queueLink['url']" wire:navigate class="text-sm">&larr; {{ $queueLink['label'] }}</flux:link></div>
    @endif
    <header class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex min-w-0 items-center gap-3">
            <span aria-hidden="true" class="hidden size-12 shrink-0 place-items-center rounded-full bg-teal-100 text-lg font-semibold text-wall-teal min-[24rem]:grid">{{ Str::limit(Str::initials($account->display_name, true), 2, '') }}</span>
            <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h1 class="font-nav text-2xl font-bold tracking-tight sm:text-3xl">{{ $account->display_name }}</h1>
                    @if ($workspaceVisit || $job)
                        <span class="inline-flex items-center gap-1.5 rounded-full bg-sky-100 px-2.5 py-1 text-xs font-medium text-sky-900">
                            <span class="size-1.5 rounded-full bg-current"></span>
                            {{ $workspaceVisit?->state->label() ?? ($job->isCancelled() ? __('Cancelled sale') : $job->production_state->label()) }}
                        </span>
                    @endif
                </div>
                @if ($contact?->fullName() && $contact->fullName() !== $account->display_name)
                    <flux:text>{{ $contact->fullName() }}</flux:text>
                @endif
                @if ($workspaceVisit)
                    <p class="mt-1 text-zinc-600">{{ $workspaceVisit->followsAnother() ? __('Return visit') : __('Estimate visit') }} · {{ $lead->primaryService()?->name ?? __('Service inquiry') }}</p>
                @else
                    <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                        @if ($phone)
                            <a href="tel:{{ $contact?->phone_normalized ?? $contact?->phone ?? $lead?->inquiry_phone_normalized ?? $lead?->inquiry_phone }}" class="text-wall-teal underline">{{ $phone }}</a>
                        @endif
                        @if ($email)
                            <a href="mailto:{{ $email }}" class="break-all text-wall-teal underline">{{ $email }}</a>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            @can('view', $account)
                <flux:dropdown align="end">
                    <flux:button icon="ellipsis-horizontal">{{ __('Customer') }}</flux:button>
                    <flux:menu>
                        @if (! $account->isArchived() && Auth::user()->can('create', Lead::class))
                            <flux:menu.item icon="plus" :href="route('leads.create', ['customer' => $account->id])" wire:navigate>{{ __('Start a new inquiry') }}</flux:menu.item>
                        @endif
                        <flux:menu.item icon="user" :href="route('customers.show', [...$context, 'stage' => $viewing])" wire:navigate>{{ __('Customer details') }}</flux:menu.item>
                        <flux:menu.item icon="clock" :href="route('customers.workspace', [...$context, 'stage' => $viewing, 'from' => 'journey'])" wire:navigate>{{ __('Activity & notes') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @endcan
            @if ($workspaceVisit && $workspaceVisit->stands())
                @can('create', [Estimate::class, $lead])
                    <flux:button variant="primary" icon="calculator" :href="$editorUrl ?? $estimateUrl" wire:navigate>
                        {{ $editorUrl ? __('Open estimate') : ($this->visitEstimates->isEmpty() ? __('Build estimate') : __('View estimates')) }}
                    </flux:button>
                @endcan
            @elseif ($job && ! $toolOpen && ! $editingHandoff)
                <flux:button icon="clipboard-document-list" :href="JobJourneyStep::panelUrl($job, 'details', $panelContext)" wire:navigate>{{ __('Job details') }}</flux:button>
            @endif
        </div>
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
        <div class="min-w-0 wrap-anywhere" data-test="selected-customer-work"
            @if ($workspaceVisit) x-data="{ stagesOpen: false }" @endif
            @if (request()->routeIs('projects.show') && $panel === 'details')
                data-job-link="{{ route('customers.journey', ['account' => $account, 'project' => $job, ...$queueContext]) }}"
            @endif>
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 text-xs text-zinc-600">
                <p class="font-semibold text-wall-teal tabular-nums" data-test="selected-work-number">
                    {{ $job === null ? __('Inquiry #:number', ['number' => $lead->id]) : __('Job #:number', ['number' => $job->id]) }}
                    @if ($job?->awaiting_deposit && ! $job->isCancelled())
                        · {{ $job->handoff_exists ? __('Handoff complete') : __('Handoff pending') }}
                        · {{ __('Deposit pending') }}
                    @elseif ($current !== null)
                        · {{ __($this::STAGES[$current]) }}
                    @endif
                </p>
                <div class="flex flex-wrap items-baseline gap-2">
                    @unless ($workspaceVisit)<span class="text-sm font-semibold text-ink">{{ $job?->title ?? $lead?->primaryService()?->name ?? __('Service inquiry') }}</span>@endunless
                    <span>{{ $job?->location->name ?? $lead?->location?->name ?? __('Unrouted') }} @if ($property = $workspaceVisit?->property ?? $job?->property ?? $lead?->property) · {{ $property->summary() }} @endif</span>
                </div>
                @if ($visit !== null)
                    <flux:text size="sm" class="{{ $workspaceVisit ? 'sr-only' : '' }}">{{ __('Visit') }} · {{ $visit->starts_at->copy()->timezone($visit->timezone)->format('M j, Y g:i A T') }} · {{ $visit->salesperson_name }}</flux:text>
                @endif
            </div>
            @if ($next && ! $editingHandoff)
                <section aria-label="{{ __('Next step') }}" data-test="journey-next-step" class="mt-3 rounded-xl border border-banana/70 bg-banana/10 px-4 py-3">
                    <div class="flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between" @if ($ownHandoff) data-test="handoff-prompt" role="status" @endif>
                        <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-4 gap-y-1">
                            <p class="font-semibold">{{ __('Next step') }} · {{ $nextPanel ? __($panels[$nextPanel]) : __($this::STAGES[$next['stage']]) }}</p>
                            @if (! $next['url'] || $alreadyOpen)
                                <flux:heading level="3">{{ $next['action'] }}</flux:heading>
                            @endif
                            <p class="text-sm font-semibold text-ink">{{ __('Owner') }} · {{ $next['owner'] }}</p>
                            @if ($ownHandoff)
                                <p class="text-sm text-zinc-700">{{ __('This job is waiting for your handoff.') }}</p>
                            @endif
                            <p class="w-full text-sm text-zinc-700">{{ $next['detail'] }}</p>
                        </div>
                        @if (! $toolOpen && $viewing === 'handoff' && $job !== null && Auth::user()->can('take', $job))
                            <flux:button variant="primary" href="#production-handoff-review">{{ __('Review handoff') }}</flux:button>
                        @elseif ($next['url'] && ! $alreadyOpen)
                            @php
                                $prepareHandoff = $ownHandoff && $next['stage'] === 'handoff' && ! $paymentStep;
                                $destination = $prepareHandoff ? route('projects.handoff', $job) : $next['url'];
                            @endphp
                            <flux:button :variant="$toolOpen ? 'outline' : 'primary'" class="max-w-full h-auto! min-h-10 whitespace-normal! py-2 text-center wrap-anywhere sm:max-w-xs sm:shrink-0" :href="ProjectQueueReturn::carry($destination, $nextPanel ? $panelContext : $queueContext)" wire:navigate>
                                {{ $prepareHandoff && $job->handoff_draft_saved_at !== null ? __('Resume sales handoff') : $next['action'] }}
                            </flux:button>
                        @endif
                    </div>
                </section>
            @elseif (! $next)
                <p data-test="journey-previous-work" class="mt-3 text-sm text-zinc-700">{{ __('Previous work') }} · {{ $job === null ? __(($visit?->state ?? $lead->status)->label()) : ($job->isCancelled() ? __('Cancelled sale') : __('Financially closed')) }} · {{ __('No next step') }}</p>
            @endif
            @if ($lead !== null)
                <nav aria-label="{{ __('Work records') }}" class="mt-2 flex flex-wrap items-center gap-x-5 border-b border-zinc-300 text-sm font-medium text-zinc-600 [&>a]:inline-flex [&>a]:min-h-10 [&>a]:items-center [&>a]:border-b-3 [&>a]:border-transparent [&>a:hover]:text-wall-teal">
                    @if ($workspaceVisit)
                        <a href="#lead-appointment" class="border-banana! font-semibold text-ink">{{ __('Appointment') }}</a>
                    @endif
                    <a href="{{ ! $toolOpen && in_array($viewing, ['lead', 'appointment'], true) ? '#discovery' : route('customers.journey', [...$context, 'stage' => 'lead']).'#discovery' }}">{{ __('Discovery') }}</a>
                    <a @class(['border-banana! font-semibold text-ink' => ! $toolOpen && $viewing === 'estimate']) href="{{ ! $toolOpen && $viewing === 'estimate' ? '#estimates' : $estimateUrl }}">{{ __('Estimates') }}</a>
                    @if ($workspaceVisit)
                        <a href="#visit-notes">{{ __('Notes & photos') }}</a>
                    @endif
                    @if ($job?->proposal->agreement !== null)
                        <a href="{{ route('leads.agreement', [$lead, $job->proposal->agreement]) }}" wire:navigate data-test="journey-agreement">{{ __('Signed agreement') }}</a>
                    @endif
                    <a href="{{ route('leads.show', $lead) }}#contact-attempts">{{ __('Contact history') }}</a>
                    @if ($reportUrl)
                        <a href="{{ $reportUrl }}" wire:navigate>{{ __('Report') }}</a>
                    @endif
                    @if ($workspaceVisit)
                        <button type="button" class="ms-auto inline-flex min-h-10 cursor-pointer items-center gap-1 text-wall-teal" x-on:click="stagesOpen = ! stagesOpen" x-bind:aria-expanded="stagesOpen" aria-controls="job-stages">
                            {{ __('Job stages') }} <flux:icon.chevron-down class="size-4" />
                        </button>
                    @endif
                </nav>
            @endif
            <nav id="job-stages" aria-label="{{ __('Job stages') }}" class="mt-4" @if ($workspaceVisit) x-cloak x-show="stagesOpen" @endif>
                <ol class="grid grid-cols-3 gap-y-2 sm:flex">
                    @foreach ($stages as $key => $label)
                        @php
                            $earlier = $current !== null && $loop->index < array_search($current, array_keys($stages), true);
                        @endphp
                        <li wire:key="stage-{{ $key }}" class="relative flex justify-center sm:flex-1">
                            @unless ($loop->last)
                                <span aria-hidden="true" @class(['absolute start-1/2 top-[0.7rem] h-0.5 w-full', 'bg-wall-teal/60' => $earlier, 'bg-zinc-300' => ! $earlier, 'max-sm:hidden' => $loop->iteration % 3 === 0])></span>
                            @endunless
                            <a href="{{ route('customers.journey', [...$context, 'stage' => $key]) }}" wire:navigate
                                @if (! $toolOpen && $viewing === $key) aria-current="page" @endif
                                @class(['relative flex min-h-11 flex-col items-center gap-1 rounded-sm px-1 text-center text-xs focus-visible:outline-2 focus-visible:outline-wall-teal hover:text-wall-teal hover:underline', 'font-bold text-ink' => ! $toolOpen && $viewing === $key, 'text-zinc-600' => $toolOpen || $viewing !== $key])>
                                <span aria-hidden="true" @class(['grid size-6 shrink-0 place-items-center rounded-full border text-xs font-semibold tabular-nums', 'border-banana bg-banana text-ink ring-4 ring-banana/25' => $current === $key, 'border-wall-teal bg-wall-teal text-white' => $earlier, 'border-zinc-300 bg-card' => ! $earlier && $current !== $key])>{{ $loop->iteration }}</span>
                                <span @class(['underline decoration-banana decoration-2 underline-offset-4' => ! $toolOpen && $viewing === $key && $key !== $current])>{{ __($label) }} @if ($current === $key)<span class="sr-only">{{ __('Current stage') }}</span>@endif</span>
                            </a>
                        </li>
                    @endforeach
                </ol>
            </nav>
            @if ($job !== null)
                <nav aria-label="{{ __('Job tools') }}" class="mt-3 flex flex-wrap items-center gap-x-1 border-b border-zinc-300 text-sm font-medium">
                    @foreach ($panels as $name => $label)
                        @if ($panel === $name)
                            <span class="border-b-3 border-banana px-2.5 py-2.5 font-semibold text-ink" aria-current="page">{{ __($label) }}</span>
                        @else
                            <a class="border-b-3 border-transparent px-2.5 py-2.5 text-zinc-600 hover:border-wall-teal hover:text-wall-teal" href="{{ JobJourneyStep::panelUrl($job, $name, $panelContext) }}" wire:navigate>{{ __($label) }}</a>
                        @endif
                    @endforeach
                    @if ($panel && ! $job->isCancelled())
                        <a class="ms-auto px-2 py-2 underline underline-offset-2" href="{{ route('customers.journey', [...$context, 'stage' => $stage]) }}" wire:navigate>{{ __('Return to :stage', ['stage' => __($this::STAGES[$viewing])]) }}</a>
                    @endif
                </nav>
            @endif
        </div>

        @if ($caseId !== null)
            <livewire:pages::projects.warranty-case :project="$job" :warranty-case="$job->warrantyCases()->findOrFail($caseId)" :journey-account-id="$account->id" :key="'journey-warranty-case-'.$caseId" />
        @elseif ($panel && $job)
            <div id="project-step-{{ $panel }}" class="scroll-mt-24 sm:scroll-mt-64">
                @switch ($panel)
                    @case ('details')
                        <livewire:pages::projects.show :project="$job" :journey-account-id="$account->id" :key="'journey-details-'.$job->id" />
                        @break
                    @case ('changes')
                        <livewire:pages::projects.change-orders :project="$job" :journey-account-id="$account->id" :key="'journey-changes-'.$job->id" />
                        @break
                    @case ('payments')
                        <livewire:pages::projects.payments :project="$job" :journey-account-id="$account->id" :queue-context="$queueContext" :key="'journey-payments-'.$job->id" />
                        @break
                    @case ('adjustments')
                        <livewire:pages::projects.adjustments :project="$job" :journey-account-id="$account->id" :key="'journey-adjustments-'.$job->id" />
                        @break
                    @case ('costing')
                        <livewire:pages::projects.job-costing :project="$job" :journey-account-id="$account->id" :key="'journey-costing-'.$job->id" />
                        @break
                    @case ('ambassador')
                        <livewire:pages::projects.ambassador :project="$job" :journey-account-id="$account->id" :key="'journey-ambassador-'.$job->id" />
                        @break
                    @case ('warranty')
                        <livewire:pages::projects.warranty :project="$job" :journey-account-id="$account->id" :queue-context="$queueContext" :key="'journey-warranty-'.$job->id" />
                        @break
                @endswitch
            </div>
        @elseif ($viewing === 'lead' && $lead !== null)
            <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-5 text-sm wrap-anywhere text-ink shadow-sm" data-test="journey-lead-workspace">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="font-nav text-base font-semibold tracking-tight">{{ __('Lead details') }}</h2>
                    <x-lead-status pill :status="$lead->status" />
                    <flux:button size="sm" class="sm:ms-auto" :href="route('leads.show', $lead)" icon:trailing="arrow-up-right" wire:navigate>{{ __('Open lead') }}</flux:button>
                </div>
                <div class="grid gap-4 sm:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                    <div class="space-y-1 rounded-lg bg-ink/4 p-3.5">
                        <p class="text-xs text-zinc-600">{{ __('Original request') }}</p>
                        <p class="whitespace-pre-line">{{ $lead->inquiry_message ?? __('No message provided.') }}</p>
                    </div>
                    <dl class="space-y-2">
                        <div class="flex flex-wrap justify-between gap-x-2">
                            <dt class="text-zinc-600">{{ __('Assigned to') }}</dt>
                            <dd class="font-medium">{{ $lead->assignee?->name ?? __('Unassigned') }}</dd>
                        </div>
                        <div class="flex flex-wrap justify-between gap-x-2">
                            <dt class="text-zinc-600">{{ __('Received') }}</dt>
                            <dd><x-local-time :at="$lead->received_at" /></dd>
                        </div>
                        <div class="flex flex-wrap justify-between gap-x-2">
                            <dt class="text-zinc-600">{{ __('Project size') }}</dt>
                            <dd>{{ $lead->projectSize?->name ?? __('Not classified') }}</dd>
                        </div>
                        @if (in_array($lead->status, [LeadStatus::New, LeadStatus::Working], true))
                            @php
                                $totalFields = count(\App\Actions\Leads\QualifyLead::REQUIREMENTS);
                            @endphp
                            <div class="flex flex-wrap justify-between gap-x-2">
                                <dt class="text-zinc-600">{{ __('Qualification') }}</dt>
                                <dd>{{ __(':complete of :total fields', ['complete' => $totalFields - count($lead->qualificationGaps()), 'total' => $totalFields]) }}</dd>
                            </div>
                        @endif
                    </dl>
                </div>
                <nav aria-label="{{ __('Lead workspace') }}" class="flex flex-wrap gap-x-5 gap-y-2 border-t border-zinc-200 pt-3 font-medium text-wall-teal">
                    <a class="hover:underline" href="{{ route('leads.show', $lead) }}#contact-attempts">{{ __('Contact log') }}</a>
                    <a class="hover:underline" href="{{ route('leads.show', $lead) }}#lead-notes">{{ __('Notes') }}</a>
                    @if ($lead->isActive())
                        <a class="hover:underline" href="{{ route('leads.show', $lead) }}#booking-qualification">{{ $lead->isWithSales() ? __('Next step') : __('Follow-up') }}</a>
                    @endif
                    <a class="hover:underline" href="{{ route('customers.journey', [...$context, 'stage' => 'appointment']) }}#lead-appointment">{{ __('Appointment') }}</a>
                    <a class="hover:underline" href="{{ route('leads.show', $lead) }}#lead-activity">{{ __('Recent activity') }}</a>
                </nav>
            </section>
            <livewire:pages::leads.discovery :lead="$lead" :journey-account-id="$account->id" :key="'journey-discovery-'.$lead->id" />
        @elseif ($viewing === 'appointment' && $lead !== null)
            <livewire:pages::leads.appointment :lead="$lead" :journey-account-id="$account->id" :journey-appointment-id="$appointmentId" :has-visit-brief="$workspaceVisit !== null" :key="'journey-appointment-'.$lead->id.'-'.$appointmentId.'-'.$workspaceVisit?->id" />
            @if ($workspaceVisit)
                <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1.65fr)_minmax(18rem,1fr)]">
                    <div class="min-w-0 space-y-5">
                        <x-lead.visit-brief :$lead :visit="$workspaceVisit" :notes="$this->visitNotes" :media="$this->visitMedia" :$reportUrl :$editorUrl :$estimateUrl />
                        <livewire:pages::leads.discovery :lead="$lead" :journey-account-id="$account->id" :key="'journey-discovery-'.$lead->id" />
                    </div>
                    <x-lead.visit-sidebar :$lead :visit="$workspaceVisit" :$contact :$phone :$email :$editorUrl :$estimateUrl :estimates="$this->visitEstimates" />
                </div>
            @else
                <livewire:pages::leads.discovery :lead="$lead" :journey-account-id="$account->id" :key="'journey-discovery-'.$lead->id" />
            @endif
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
                <flux:button :href="JobJourneyStep::panelUrl($job, 'details', $panelContext)" wire:navigate>{{ __('View cancelled job') }}</flux:button>
            </div>
        @elseif ($viewing === 'handoff')
            <x-project.handoff-owners :lead="$lead" :job="$job" :visit="$this->handoffVisit" :queue="$queueContext" :payment-context="$panelContext" />
            <div id="journey-handoff" class="flex scroll-mt-20 flex-col gap-4">
            @if (! $editingHandoff && $job->handoff !== null && (Auth::user()->hasPermissionAt(Permission::ProductionAccess, $job->location) || Auth::user()->cannot('completeHandoff', $job)))
                <livewire:pages::projects.handoff-review :project="$job" :account-id="$account->id" :queue-context="$queueContext" :key="'handoff-review-'.$job->id" />
            @elseif (Auth::user()->can('completeHandoff', $job))
                <livewire:pages::projects.handoff :project="$job" :show-return-links="$editingHandoff" :queue-context="$queueContext" :journey-account-id="$account->id" :key="'journey-handoff-'.$job->id" />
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
                            <flux:link :href="JobJourneyStep::paymentsUrl($job, context: $panelContext)" wire:navigate>{{ __('Check the outstanding deposit') }}</flux:link>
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
        @elseif ($handoff = JobJourneyStep::financeHandoff($job, Payments::for($job)->final() !== null))
            <x-project.finance-handoff :queue="$queueContext" :handoff="$handoff" :project="$job" />
        @else
            <div class="flex flex-col items-start gap-2 rounded-xl border border-zinc-200 bg-card p-5">
                <flux:text>{{ __('The walkthrough and signoff open when all work is finished and the job has a Production Manager.') }}</flux:text>
                <flux:link :href="route('customers.journey', [...$context, 'stage' => 'production'])" wire:navigate>{{ __('Go to production') }}</flux:link>
            </div>
        @endif
    @elseif ($choices === 0)
        <flux:text>{{ __('No inquiries or jobs are available for this customer yet.') }}</flux:text>
    @endif
    @endif
</section>
