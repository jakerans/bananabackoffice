<?php

use App\Actions\Notes\AddNote;
use App\Actions\Notes\RemoveNote;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\AgreementEmail;
use App\Models\Attachment;
use App\Models\AuditEvent;
use App\Models\ContactAttempt;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use App\Models\Lead;
use App\Models\Note;
use App\Models\Project;
use App\Models\WorkPackage;
use App\Support\Customers\CustomerActivity;
use App\Support\Projects\ProjectQueueReturn;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

return new #[Title('Customer activity & notes')] class extends Component {
    use WithPagination;

    #[Url(history: true)]
    public string $section = 'history';

    #[Locked]
    public Account $account;

    #[Locked]
    public string $returnContext = 'customer';

    #[Locked]
    public ?int $returnLeadId = null;

    #[Locked]
    public ?int $returnProjectId = null;

    #[Locked]
    public ?int $returnAppointmentId = null;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    #[Locked]
    public ?string $returnStage = null;

    public string $noteBody = '';

    public string $noteLeadId = '';

    #[Locked]
    public ?int $pendingNoteId = null;

    public function mount(Account $account): void
    {
        $this->authorize('view', $account);

        $this->account = $account;

        $from = request()->query('from');
        if ($from === 'journey') {
            $this->returnContext = 'journey';
            $this->returnLeadId = $this->contextId('lead');
            $this->returnProjectId = $this->contextId('project');
            $this->returnAppointmentId = $this->contextId('appointment');
            $this->queueContext = ProjectQueueReturn::parameters(request()->query(), Auth::user());
            $stage = request()->query('stage');
            abort_unless($stage === null || in_array($stage, ['lead', 'appointment', 'estimate', 'handoff', 'production', 'completion'], true), 404);
            $this->returnStage = $stage;
            $this->checkJourneyContext();
        } elseif ($from === 'lead') {
            $lead = $this->visibleLeads->find(request()->integer('lead'));
            if ($lead !== null) {
                $this->returnContext = 'lead';
                $this->returnLeadId = $lead->id;
            }
        }

        $sourceLead = $this->returnLeadId ?? $this->journeyProject?->lead_id;
        $this->noteLeadId = (string) ($sourceLead === null
            ? ($this->writableLeads->count() === 1 ? $this->writableLeads->first()->id : '')
            : ($this->writableLeads->find($sourceLead)->id ?? ''));
    }

    private function contextId(string $key): ?int
    {
        $value = request()->query($key);
        if ($value === null) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return $id;
    }

    /**
     * Recheck the customer boundary on every request, not only the first page load.
     */
    public function hydrate(): void
    {
        $this->authorize('view', $this->account);
        $this->checkJourneyContext();
    }

    private function checkJourneyContext(): void
    {
        if ($this->returnContext === 'journey') {
            abort_if($this->returnLeadId !== null && $this->visibleLeads->find($this->returnLeadId) === null, 404);
            abort_if($this->returnProjectId !== null && $this->journeyProject === null, 404);
            if ($this->returnAppointmentId !== null) {
                $lead = $this->visibleLeads->find($this->returnLeadId);
                abort_unless($lead?->appointments()->whereKey($this->returnAppointmentId)
                    ->where('account_id', $this->account->id)
                    ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys())->exists(), 404);
            }
        }
    }

    /**
     * The customer's Leads this person can see now, never all related Leads.
     *
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function visibleLeads(): Collection
    {
        return $this->account->leads()
            ->visibleTo(Auth::user())
            ->with(['location', 'services'])
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Only Lead contexts where the existing note policy permits a new note.
     *
     * @return Collection<int, Lead>
     */
    #[Computed]
    public function writableLeads(): Collection
    {
        $user = Auth::user();

        return $this->visibleLeads
            ->filter(fn (Lead $lead): bool => $user->can('create', [Note::class, $lead]))
            ->values();
    }

    /**
     * Notes remain attached to their original Lead and are unified here only for reading.
     * Removed notes appear as tombstones so history remains visible without showing removed text.
     *
     * @return LengthAwarePaginator<int, Note>
     */
    #[Computed]
    public function notes(): LengthAwarePaginator
    {
        return Note::query()
            ->where('notable_type', (new Lead)->getMorphClass())
            ->whereIn('notable_id', $this->visibleLeadIds())
            ->with(['author', 'removedBy', 'notable.location', 'notable.services'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: 10, pageName: 'notesPage');
    }

    /**
     * Major business events only. Raw audit values and non-business audit events never leave the query.
     *
     * @return LengthAwarePaginator<int, AuditEvent>
     */
    #[Computed]
    public function activity(): LengthAwarePaginator
    {
        $user = Auth::user();
        $accountType = $this->account->getMorphClass();
        $leadType = (new Lead)->getMorphClass();
        $leadIds = $this->visibleLeadIds();
        $leadLocationIds = $user->locationsWhere(Permission::ViewLeads)->modelKeys();
        $seesCentralEvents = $user->hasPermissionAcrossAllLocations(Permission::ViewUnroutedLeads);
        $projectType = (new Project)->getMorphClass();
        $projectIds = $this->visibleProjectIds();

        $events = AuditEvent::query()
            ->whereIn('action', CustomerActivity::actions())
            ->where(function (Builder $query) use ($accountType, $leadType, $leadIds, $leadLocationIds, $seesCentralEvents, $projectType, $projectIds): void {
                $query->where(function (Builder $account) use ($accountType): void {
                    $account->where('subject_type', $accountType)->where('subject_id', $this->account->id);
                })->orWhere(function (Builder $projects) use ($projectType, $projectIds): void {
                    $projects->where('subject_type', $projectType)->whereIn('subject_id', $projectIds);
                })->orWhere(function (Builder $leads) use ($leadType, $leadIds, $leadLocationIds, $seesCentralEvents): void {
                    $leads
                        ->where('subject_type', $leadType)
                        ->whereIn('subject_id', $leadIds)
                        ->where(function (Builder $eventLocation) use ($leadLocationIds, $seesCentralEvents): void {
                            $eventLocation->whereIn('location_id', $leadLocationIds);

                            if ($seesCentralEvents) {
                                $eventLocation->orWhereNull('location_id');
                            }
                        });
                });
            })
            ->orWhere(function (Builder $jobs) use ($user, $projectType): void {
                $jobs->where('subject_type', $projectType)
                    ->whereIn('action', CustomerActivity::jobActions())
                    ->whereIn('location_id', $user->locationsWhere(Permission::ViewProjects)->modelKeys())
                    ->whereIn('subject_id', $this->account->projects()->visibleOnJourneyTo($user)->select('projects.id'));
            })
            ->with(['location', 'subject'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: 10, pageName: 'activityPage');

        $events->getCollection()->loadMorph('subject', [Lead::class => ['services'], Project::class => ['location']]);

        return $events;
    }

    /**
     * Attempts stay separate from activity. Both the Lead now and the location
     * when contact was made must be visible. Never transfer a previous customer's
     * attempts to a different account when someone corrects a link.
     *
     * @return LengthAwarePaginator<int, ContactAttempt>
     */
    #[Computed]
    public function attempts(): LengthAwarePaginator
    {
        return ContactAttempt::query()->visibleTo(Auth::user())
            ->whereIn('lead_id', $this->visibleLeadIds())
            ->where(fn (Builder $links) => $links->whereNull('account_id')->orWhere('account_id', $this->account->id))
            ->with('location')
            ->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate(perPage: 10, pageName: 'attemptsPage');
    }

    /** @return Builder<Estimate> */
    private function visibleEstimates(): Builder
    {
        return Estimate::query()->whereNull('archived_at')
            ->whereIn('lead_id', $this->visibleLeadIds())
            ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys());
    }

    /** @return LengthAwarePaginator<int, EstimateEmail> */
    #[Computed]
    public function estimateEmails(): LengthAwarePaginator
    {
        return EstimateEmail::query()
            ->whereIn('estimate_id', $this->visibleEstimates()->select('id'))
            ->with('estimate:id,lead_id')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(perPage: 5, columns: ['id', 'estimate_id', 'outcome', 'created_at', 'opened_at', 'declined_at'], pageName: 'estimateEmailsPage');
    }

    /** @return LengthAwarePaginator<int, AgreementEmail> */
    #[Computed]
    public function agreementEmails(): LengthAwarePaginator
    {
        return AgreementEmail::query()
            ->whereIn('lead_id', $this->visibleLeadIds())
            ->whereHas('agreement', fn (Builder $query) => $query->whereColumn('agreements.lead_id', 'agreement_emails.lead_id')
                ->whereIn('location_id', Auth::user()->locationsWhere(Permission::ViewLeads)->modelKeys()))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(perPage: 5, columns: ['id', 'lead_id', 'agreement_id', 'outcome', 'created_at'], pageName: 'agreementEmailsPage');
    }

    /**
     * Only sales attachments and work photos belong here. Receipts, job costs
     * and compliance files retain their separate access rules.
     *
     * @return LengthAwarePaginator<int, Attachment>
     */
    #[Computed]
    public function files(): LengthAwarePaginator
    {
        $jobs = $this->account->projects()->visibleOnJourneyTo(Auth::user())->select('projects.id');

        $files = Attachment::query()->shown()
            ->where(function (Builder $sources) use ($jobs): void {
                $sources->where(function (Builder $estimates): void {
                    $estimates->where('attachable_type', (new Estimate)->getMorphClass())
                        ->whereIn('attachable_id', $this->visibleEstimates()->select('id'));
                })->orWhere(function (Builder $projects) use ($jobs): void {
                    $projects->where('attachable_type', (new Project)->getMorphClass())
                        ->whereIn('kind', array_keys((new Project)->photoKinds()))
                        ->whereIn('attachable_id', $jobs);
                })->orWhere(function (Builder $packages) use ($jobs): void {
                    $packages->where('attachable_type', (new WorkPackage)->getMorphClass())
                        ->whereIn('kind', array_keys((new WorkPackage)->photoKinds()))
                        ->whereIn('attachable_id', WorkPackage::query()->whereIn('project_id', $jobs)->select('id'));
                });
            })
            ->with('attachable')->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(perPage: 12, pageName: 'filesPage');

        $files->getCollection()->loadMorph('attachable', [
            Estimate::class => ['lead.location'],
            Project::class => ['location'],
            WorkPackage::class => ['project.location'],
        ]);

        return $files;
    }

    public function addNote(AddNote $addNote): void
    {
        $this->authorize('view', $this->account);

        $this->validate(
            [
                'noteLeadId' => ['required', 'integer'],
                'noteBody' => ['required', 'string', 'max:'.AddNote::MAX_LENGTH],
            ],
            ['noteBody.required' => __('Write the note before adding it.')],
            ['noteLeadId' => 'context', 'noteBody' => 'note'],
        );

        $lead = $this->visibleLead((int) $this->noteLeadId);

        $this->authorize('create', [Note::class, $lead]);

        $addNote->handle($lead, Auth::user(), $this->noteBody);

        $this->noteBody = '';
        $this->resetPage(pageName: 'notesPage');
        unset($this->notes);

        Flux::toast(variant: 'success', text: __('Note added.'));
    }

    public function openRemoveNote(int $noteId): void
    {
        $note = $this->visibleNote($noteId);

        $this->authorize('remove', $note);

        $this->pendingNoteId = $note->id;

        Flux::modal('remove-customer-note-confirmation')->show();
    }

    public function confirmRemoveNote(RemoveNote $removeNote): void
    {
        $note = $this->visibleNote($this->pendingNoteId ?? abort(404));

        $this->authorize('remove', $note);

        $removeNote->handle($note, Auth::user());

        $this->reset('pendingNoteId');
        $this->resetPage(pageName: 'notesPage');
        unset($this->notes);

        Flux::modal('remove-customer-note-confirmation')->close();
        Flux::toast(variant: 'success', text: __('Note removed.'));
    }

    #[Computed]
    public function journeyProject(): ?Project
    {
        if ($this->returnProjectId === null) {
            return null;
        }

        return $this->account->projects()->visibleOnJourneyTo(Auth::user())
            ->when($this->returnLeadId !== null, fn (Builder $query) => $query->where('lead_id', $this->returnLeadId))
            ->find($this->returnProjectId);
    }

    /** @return array<string, int|string> */
    #[Computed]
    public function workContext(): array
    {
        return array_filter([
            'lead' => $this->returnLeadId,
            'project' => $this->returnProjectId,
            'stage' => $this->returnStage,
            'appointment' => $this->returnAppointmentId,
            ...$this->queueContext,
        ]);
    }

    #[Computed]
    public function backUrl(): string
    {
        if ($this->returnContext === 'journey') {
            return route('customers.journey', ['account' => $this->account, ...$this->workContext]);
        }

        if ($this->returnContext === 'lead' && ($lead = $this->visibleLeads->find($this->returnLeadId)) !== null) {
            return route('leads.show', $lead);
        }

        return route('customers.journey', $this->account);
    }

    public function activityLabel(AuditEvent $event): string
    {
        return CustomerActivity::label($event->action);
    }

    public function leadLabel(Lead $lead): string
    {
        $service = $lead->primaryService()?->name;

        return $service === null
            ? __('Lead #:id', ['id' => $lead->id])
            : __(':service lead', ['service' => $service]);
    }

    /** @return list<int> */
    private function visibleLeadIds(): array
    {
        return array_values($this->account->leads()->visibleTo(Auth::user())
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * The customer's Projects this person may see: at a location where they
     * see Projects, or from a Lead they may see.
     *
     * @return list<int>
     */
    private function visibleProjectIds(): array
    {
        $user = Auth::user();

        return array_values($this->account->projects()
            ->where(function (Builder $visible) use ($user): void {
                $visible
                    ->whereIn('location_id', $user->locationsWhere(Permission::ViewProjects)->modelKeys())
                    ->orWhereIn('lead_id', $this->account->leads()->visibleTo($user)->select('leads.id'));
            })
            ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    private function visibleLead(int $leadId): Lead
    {
        return $this->account->leads()->visibleTo(Auth::user())->findOrFail($leadId);
    }

    private function visibleNote(int $noteId): Note
    {
        $note = Note::query()
            ->where('notable_type', (new Lead)->getMorphClass())
            ->whereIn('notable_id', $this->visibleLeadIds())
            ->findOrFail($noteId);

        return $note->setRelation('notable', $this->visibleLead($note->notable_id));
    }

}; ?>

<section class="mx-auto flex w-full max-w-7xl flex-col gap-5 wrap-anywhere">
    <div>
        <flux:link :href="$this->backUrl" wire:navigate class="text-sm" data-test="workspace-back">&larr; {{ $returnContext === 'lead' ? __('Back to lead') : __('Back to customer') }}</flux:link>
    </div>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div class="flex flex-col gap-2">
            <h1 class="font-nav text-2xl font-bold tracking-tight sm:text-3xl">{{ $account->display_name }}</h1>
            <flux:subheading>{{ __('Customer history') }}</flux:subheading>
        </div>

        <flux:button size="sm" :href="route('customers.show', ['account' => $account, ...$this->workContext])" wire:navigate>{{ __('Customer details') }}</flux:button>
    </div>

    @php
        $sections = ['history' => __('Activity & notes'), 'communications' => __('Communications'), 'files' => __('Photos & files')];
        if ($this->visibleLeads->isEmpty()) {
            unset($sections['communications']);
        }
        $activeSection = isset($sections[$section]) ? $section : 'history';
    @endphp
    <nav aria-label="{{ __('Customer history') }}" class="flex flex-wrap gap-x-1 border-b border-zinc-200 text-sm">
        @foreach ($sections as $key => $label)
            <button type="button" wire:key="history-{{ $key }}" wire:click="$set('section', '{{ $key }}')" @if ($activeSection === $key) aria-current="page" @endif
                @class(['min-h-11 cursor-pointer border-b-3 px-2.5 py-2 font-medium sm:px-4', 'border-banana bg-banana/10 text-ink' => $activeSection === $key, 'border-transparent text-zinc-600 hover:text-wall-teal' => $activeSection !== $key])>{{ $label }}</button>
        @endforeach
    </nav>

    @if ($activeSection === 'files')
        <div wire:key="customer-files" class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
            <div>
                <flux:heading size="lg" level="2">{{ __('Photos & files') }}</flux:heading>
                <flux:subheading>{{ __('Estimate attachments, crew photos and walkthroughs. Files open in a new tab.') }}</flux:subheading>
            </div>
            @if ($this->files->isEmpty())
                <flux:text>{{ __('No photos or files to show.') }}</flux:text>
            @else
                <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($this->files as $file)
                        @php($source = $file->attachable)
                        @can('view', $source)
                            <li wire:key="customer-file-{{ $file->id }}" class="min-w-0 rounded-lg border border-zinc-200 bg-white p-3 text-sm">
                                <a href="{{ route('attachments.open', $file) }}" target="_blank" rel="noopener" class="flex items-center gap-3 text-wall-teal hover:underline">
                                    @if ($file->isImage())
                                        <img class="size-16 shrink-0 rounded-md bg-zinc-100 object-cover" src="{{ route('attachments.open', $file) }}" loading="lazy" alt="">
                                    @else
                                        <flux:icon.document-text class="size-8 shrink-0" />
                                    @endif
                                    <span class="font-semibold">{{ $file->displayName() }}</span>
                                </a>
                                <p class="mt-3 text-zinc-600">
                                    @if ($source instanceof Estimate)
                                        <flux:link :href="route('leads.estimate', [$source->lead_id, $source])" wire:navigate>{{ $source->attachmentDescription($file->kind) }}</flux:link>
                                    @else
                                        @php($job = $source->photoProject())
                                        <flux:link :href="route('customers.journey', ['account' => $account, 'project' => $job, ...$queueContext])" wire:navigate>{{ __('Job #:number', ['number' => $job->id]) }}</flux:link>
                                        · {{ $source->attachmentDescription($file->kind) }}
                                    @endif
                                </p>
                                @if ($file->created_at)
                                    <p class="text-xs text-zinc-600"><x-local-time :at="$file->created_at" /></p>
                                @endif
                            </li>
                        @endcan
                    @endforeach
                </ul>
                @if ($this->files->hasPages())
                    <flux:pagination :paginator="$this->files" />
                @endif
            @endif
        </div>
    @elseif ($activeSection === 'communications')
        <div wire:key="customer-communications" class="grid items-start gap-5 lg:grid-cols-2">
            <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
                <flux:heading size="lg" level="2">{{ __('Logged calls and messages') }}</flux:heading>
                <ol class="divide-y divide-zinc-200 text-sm">
                    @forelse ($this->attempts as $attempt)
                        <li wire:key="customer-attempt-{{ $attempt->id }}" class="space-y-1 py-3 first:pt-0 last:pb-0">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <strong>{{ $attempt->channel->label() }} · {{ $attempt->direction->label() }}</strong>
                                <flux:badge size="sm">{{ $attempt->disposition->label() }}</flux:badge>
                            </div>
                            <p>{{ $attempt->recordedBy() }} · <x-local-time :at="$attempt->occurred_at" /></p>
                            <p class="text-zinc-600">
                                <flux:link :href="route('leads.show', $attempt->lead_id)" wire:navigate>{{ __('Lead #:id', ['id' => $attempt->lead_id]) }}</flux:link>
                                · {{ $attempt->location?->name ?? __('Unrouted') }}
                                @if ($attempt->durationLabel()) · {{ $attempt->durationLabel() }} @endif
                            </p>
                        </li>
                    @empty
                        <li class="text-zinc-600">{{ __('No calls or messages logged.') }}</li>
                    @endforelse
                </ol>
                @if ($this->attempts->hasPages())
                    <flux:pagination :paginator="$this->attempts" />
                @endif
            </section>
            <div class="grid gap-5">
                <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
                    <flux:heading size="lg" level="2">{{ __('Estimate emails') }}</flux:heading>
                    <ol class="divide-y divide-zinc-200 text-sm">
                        @forelse ($this->estimateEmails as $delivery)
                            <li wire:key="customer-delivery-{{ $delivery->id }}" class="space-y-1 py-3 first:pt-0 last:pb-0">
                                <flux:link :href="route('leads.estimate', [$delivery->estimate->lead_id, $delivery->estimate_id])" wire:navigate>{{ __('Estimate #:id', ['id' => $delivery->estimate_id]) }}</flux:link>
                                <p>{{ $delivery->status() }} · <x-local-time :at="$delivery->created_at" /></p>
                                @if ($delivery->opened_at)
                                    <p class="text-zinc-600">{{ __('Opened') }} · <x-local-time :at="$delivery->opened_at" /></p>
                                @endif
                                @if ($delivery->declined_at)
                                    <p class="text-zinc-600">{{ __('Declined') }} · <x-local-time :at="$delivery->declined_at" /></p>
                                @endif
                            </li>
                        @empty
                            <li class="text-zinc-600">{{ __('No estimate emails recorded.') }}</li>
                        @endforelse
                    </ol>
                    @if ($this->estimateEmails->hasPages())
                        <flux:pagination :paginator="$this->estimateEmails" />
                    @endif
                </section>
                <section class="space-y-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5">
                    <flux:heading size="lg" level="2">{{ __('Agreement emails') }}</flux:heading>
                    <ol class="divide-y divide-zinc-200 text-sm">
                        @forelse ($this->agreementEmails as $copy)
                            <li wire:key="customer-copy-{{ $copy->id }}" class="space-y-1 py-3 first:pt-0 last:pb-0">
                                <flux:link :href="route('leads.agreement', [$copy->lead_id, $copy->agreement_id])" wire:navigate>{{ __('Agreement #:id', ['id' => $copy->agreement_id]) }}</flux:link>
                                <p>{{ $copy->wasSent() ? __('Copy sent') : __('Copy not sent') }} · <x-local-time :at="$copy->created_at" /></p>
                            </li>
                        @empty
                            <li class="text-zinc-600">{{ __('No agreement emails recorded.') }}</li>
                        @endforelse
                    </ol>
                    @if ($this->agreementEmails->hasPages())
                        <flux:pagination :paginator="$this->agreementEmails" />
                    @endif
                </section>
            </div>
        </div>
    @else
    <div wire:key="customer-history" class="grid items-start gap-5 lg:grid-cols-2">
        <div class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-notes">
            <div>
                <flux:heading size="lg" level="2">{{ __('Notes') }}</flux:heading>
                <flux:subheading>{{ __('One history, with each note kept in the lead where it was written.') }}</flux:subheading>
            </div>

            @if ($this->writableLeads->isNotEmpty())
                <form wire:submit="addNote" class="flex flex-col gap-3">
                    <flux:select wire:model="noteLeadId" :label="__('Lead for this note')" :placeholder="__('Choose a lead')" data-test="note-context">
                        @foreach ($this->writableLeads as $lead)
                            <flux:select.option :value="$lead->id" wire:key="note-context-{{ $lead->id }}">
                                #{{ $lead->id }} · {{ $lead->primaryService()?->name ?? __('Lead') }} · {{ $lead->location?->name ?? __('Unrouted') }} · {{ $lead->received_at->format('M j, Y') }}
                            </flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:textarea wire:model="noteBody" rows="3" :label="__('New note')" :placeholder="__('What should the team know?')" />

                    <div>
                        <flux:button type="submit" variant="primary" data-test="add-note">{{ __('Add note') }}</flux:button>
                    </div>
                </form>
            @endif

            @if ($this->notes->isEmpty())
                <flux:text data-test="no-customer-notes">{{ __('No notes yet.') }}</flux:text>
            @else
                <ul class="flex flex-col divide-y divide-zinc-200">
                    @foreach ($this->notes as $note)
                        <li wire:key="customer-note-{{ $note->id }}" class="flex flex-col gap-2 py-4 first:pt-0 last:pb-0" data-test="customer-note">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                                <div class="text-sm">
                                    <span class="font-semibold text-ink">{{ $note->author?->name ?? __('Unknown') }}</span>
                                    <span class="text-zinc-500">&middot; <x-local-time :at="$note->created_at" /></span>
                                </div>

                                @if (! $note->isRemoved())
                                    @can('remove', $note)
                                        <flux:button size="xs" variant="ghost" wire:click="openRemoveNote({{ $note->id }})" data-test="remove-note">{{ __('Remove') }}</flux:button>
                                    @endcan
                                @endif
                            </div>

                            <div class="text-sm text-zinc-600">
                                <a href="{{ route('leads.show', $note->notable) }}" wire:navigate class="font-medium text-wall-teal underline decoration-zinc-300 underline-offset-2">
                                    {{ $this->leadLabel($note->notable) }}
                                </a>
                                &middot; {{ $note->notable->location?->name ?? __('Unrouted') }}
                            </div>

                            @if ($note->isRemoved())
                                <div class="rounded-lg bg-zinc-100 p-3 text-sm text-zinc-600" data-test="removed-note">
                                    {{ __('This note was removed from view') }}
                                    @if ($note->removed_at !== null)
                                        <x-local-time :at="$note->removed_at" />
                                    @endif
                                    @if ($note->removedBy !== null)
                                        {{ __('by :name', ['name' => $note->removedBy->name]) }}
                                    @endif
                                    .
                                </div>
                            @else
                                <div class="whitespace-pre-line text-ink">{{ $note->body }}</div>
                            @endif
                        </li>
                    @endforeach
                </ul>

                @if ($this->notes->hasPages())
                    <flux:pagination :paginator="$this->notes" />
                @endif
            @endif
        </div>

        <div class="flex min-w-0 flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-4 shadow-sm sm:p-5" data-test="customer-activity">
            <div>
                <flux:heading size="lg" level="2">{{ __('Activity') }}</flux:heading>
                <flux:subheading>{{ __('Customer, lead and job milestones, newest first.') }}</flux:subheading>
            </div>

            @if ($this->activity->isEmpty())
                <flux:text data-test="no-customer-activity">{{ __('No activity yet.') }}</flux:text>
            @else
                <ol class="ms-1 flex flex-col border-s-2 border-zinc-200">
                    @foreach ($this->activity as $event)
                        <li wire:key="customer-activity-{{ $event->id }}" class="flex flex-col gap-1 pb-5 ps-4 last:pb-0" data-test="customer-activity-event">
                            <div class="relative font-semibold text-ink">
                                <span aria-hidden="true" class="absolute top-1.5 -start-[22px] size-2.5 rounded-full bg-wall-teal ring-4 ring-card"></span>
                                {{ $this->activityLabel($event) }}
                            </div>

                            <div class="text-sm text-zinc-600">
                                @if ($event->subject instanceof Lead)
                                    <a href="{{ route('leads.show', $event->subject) }}" wire:navigate class="font-medium text-wall-teal underline decoration-zinc-300 underline-offset-2">
                                        {{ $this->leadLabel($event->subject) }}
                                    </a>
                                @elseif ($event->subject instanceof Project)
                                    @can('view', $event->subject)
                                        <a href="{{ route('projects.show', $event->subject) }}" wire:navigate class="font-medium text-wall-teal underline decoration-zinc-300 underline-offset-2">{{ $event->subject->title }}</a>
                                    @else
                                        {{ $event->subject->title }}
                                    @endcan
                                @else
                                    {{ __('Customer') }}
                                @endif
                                @if ($event->location !== null)
                                    &middot; {{ $event->location->name }}
                                @endif
                            </div>

                            <div class="text-sm text-zinc-500">
                                <x-local-time :at="$event->created_at" /> &middot; {{ __('Recorded by :name', ['name' => $event->madeBy()]) }}
                            </div>
                        </li>
                    @endforeach
                </ol>

                @if ($this->activity->hasPages())
                    <flux:pagination :paginator="$this->activity" />
                @endif
            @endif
        </div>
    </div>
    @endif

    <x-confirmation-modal
        name="remove-customer-note-confirmation"
        :title="__('Remove this note?')"
        :description="__('It will no longer be shown, but its place in the customer history is kept.')"
        action="confirmRemoveNote"
        :confirm-label="__('Remove note')"
    />
</section>
