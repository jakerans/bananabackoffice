<?php

use App\Actions\Projects\CompleteProject;
use App\Enums\ColorApprovalMethod;
use App\Enums\ProjectProductionState;
use App\Models\Project;
use App\Models\ProjectCompletionStep;
use App\Models\PunchItem;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use App\Models\Subcontractor;
use App\Support\Projects\RoughTimeframe;
use App\Support\Subcontractors\TrackRecord;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * The Completion part of a Project page (docs/slice-14-work-and-closeout-plan.md,
 * step 14b; product-architecture.md, 6.8; decision 155, questions 5 to 8):
 * the internal inspection, the customer walkthrough and its punch list, and
 * the customer's signoff, with the walkthrough sheet they signed (slice 45,
 * step 45b).
 *
 * Anyone who may see the Project reads it. Its Production Manager, or a
 * manager where it is, records each step once the work is complete.
 */
return new class extends Component {
    use WithFileUploads;

    #[Locked]
    public int $projectId;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    /** Which step the open dialog records: inspection, walkthrough or signoff. */
    #[Locked]
    public string $stepKind = '';

    public string $completionDay = '';

    public string $completionPerson = '';

    public string $completionNote = '';

    public string $walkthroughSubcontractorId = '';

    public string $signoffMethod = '';

    public string $signoffResponse = '';

    /** @var TemporaryUploadedFile|null The walkthrough sheet the customer signed. */
    public $signedSheet = null;

    public string $punchDescription = '';

    public string $punchFixer = '';

    #[Locked]
    public ?int $punchItemId = null;

    public string $punchDoneOn = '';

    #[Locked]
    public ?int $journeyAccountId = null;

    public function mount(Project $project, ?int $journeyAccountId = null): void
    {
        $this->authorize('view', $project);

        $this->projectId = $project->id;
        $this->queueContext = ProjectQueueReturn::parameters(request()->query(), Auth::user());
        $this->journeyAccountId = $journeyAccountId;
    }

    public function hydrate(): void
    {
        $this->authorize('view', $this->project);

        if ($this->journeyAccountId !== null) {
            $this->authorize('viewOnJourney', [$this->project, $this->journeyAccountId]);
        }
    }

    public function updated(string $property): void
    {
        $this->resetValidation($property);
    }

    #[On('project-job-costing-changed')]
    #[On('project-payments-changed')]
    public function refreshCloseout(): void
    {
        unset($this->project);
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->with(['location', 'contact', 'account'])->findOrFail($this->projectId);
    }

    /**
     * @return Collection<int, ProjectCompletionStep>
     */
    #[Computed]
    public function steps(): Collection
    {
        return ProjectCompletionStep::query()->where('project_id', $this->projectId)->with(['subcontractor', 'signedSheets'])->orderBy('id')->get();
    }

    /**
     * @return Collection<int, PunchItem>
     */
    #[Computed]
    public function punchItems(): Collection
    {
        return PunchItem::query()->where('project_id', $this->projectId)->with('subcontractor:id,business_name')->orderBy('id')->get();
    }

    /**
     * The subcontractors who did this job, for the walkthrough (question 6).
     *
     * @return Collection<int, Subcontractor>
     */
    #[Computed]
    public function jobSubcontractors(): Collection
    {
        return Subcontractor::query()->whereKey(CompleteProject::jobSubcontractorIds($this->project)->all())->orderBy('business_name')->get();
    }

    /** @return Collection<int, Subcontractor> */
    #[Computed]
    public function repairCrews(): Collection
    {
        return CompleteProject::repairCrews($this->project)->orderBy('business_name')->get(['id', 'business_name']);
    }

    #[Computed]
    public function mayChange(): bool
    {
        return Auth::user()->can('managePreProduction', $this->project) && $this->project->production_state === ProjectProductionState::WorkComplete;
    }

    public function openStep(string $kind): void
    {
        $this->authorize('managePreProduction', $this->project);

        $this->stepKind = in_array($kind, [ProjectCompletionStep::KIND_INSPECTION, ProjectCompletionStep::KIND_WALKTHROUGH, ProjectCompletionStep::KIND_SIGNOFF], true) ? $kind : ProjectCompletionStep::KIND_INSPECTION;
        $this->completionDay = RoughTimeframe::today($this->project->location)->toDateString();
        $this->completionPerson = $this->stepKind === ProjectCompletionStep::KIND_SIGNOFF
            ? (string) ($this->project->contact?->fullName() ?? $this->project->account->display_name)
            : Auth::user()->name;
        $this->completionNote = '';
        $this->walkthroughSubcontractorId = '';
        $this->signoffMethod = '';
        $this->signoffResponse = '';
        $this->signedSheet = null;
        $this->resetValidation();

        Flux::modal('completion-step')->show();
    }

    /**
     * Choosing a subcontractor to conduct the walkthrough names them.
     */
    public function updatedWalkthroughSubcontractorId(): void
    {
        $chosen = $this->jobSubcontractors->firstWhere('id', (int) $this->walkthroughSubcontractorId);
        $this->completionPerson = $chosen->contact_name ?? Auth::user()->name;
    }

    public function saveStep(CompleteProject $completeProject): void
    {
        $this->authorize('managePreProduction', $this->project);
        $this->resetValidation();

        $sheet = $this->signedSheet instanceof TemporaryUploadedFile ? $this->signedSheet : null;

        if ($this->stepKind === ProjectCompletionStep::KIND_SIGNOFF) {
            $this->validate(['signoffResponse' => 'required|in:satisfied,concerns'], [
                'signoffResponse.required' => __('Choose the homeowner’s response.'),
            ]);
        }

        match ($this->stepKind) {
            ProjectCompletionStep::KIND_WALKTHROUGH => $completeProject->walkthrough($this->project, $this->completionDay, $this->completionPerson, $this->walkthroughSubcontractorId === '' ? null : (int) $this->walkthroughSubcontractorId, $this->completionNote, Auth::user()),
            ProjectCompletionStep::KIND_SIGNOFF => $completeProject->signOff($this->project, $this->completionPerson, $this->signoffMethod, $this->completionDay, $this->signoffResponse === 'satisfied', $this->completionNote, Auth::user(), $sheet),
            default => $completeProject->inspect($this->project, $this->completionDay, $this->completionPerson, $this->completionNote, Auth::user()),
        };

        $this->signedSheet = null;
        $this->saved('completion-step', __('Recorded.'));
    }

    public function openPunch(): void
    {
        $this->authorize('managePreProduction', $this->project);

        $this->punchDescription = '';
        $this->punchFixer = match ($this->repairCrews->count()) {
            0 => PunchItem::FIXER_BANANA,
            1 => (string) $this->repairCrews->sole()->id,
            default => '',
        };
        $this->resetValidation();

        Flux::modal('punch-item')->show();
    }

    public function savePunch(CompleteProject $completeProject): void
    {
        $this->authorize('managePreProduction', $this->project);
        $this->resetValidation();

        $crewId = ctype_digit($this->punchFixer) ? (int) $this->punchFixer : null;
        $fixer = $crewId === null ? $this->punchFixer : PunchItem::FIXER_SUBCONTRACTOR;
        $completeProject->addPunchItem($this->project, $this->punchDescription, $fixer, Auth::user(), $crewId);

        $this->saved('punch-item', __('Punch item added.'));
    }

    public function openPunchDone(int $itemId): void
    {
        $this->authorize('managePreProduction', $this->project);

        $this->punchItemId = $this->punchItems->firstWhere('id', $itemId)->id ?? abort(409, __('This punch item is no longer here. Reload the page.'));
        $this->punchDoneOn = RoughTimeframe::today($this->project->location)->toDateString();
        $this->resetValidation();

        Flux::modal('punch-done')->show();
    }

    public function savePunchDone(CompleteProject $completeProject): void
    {
        $this->authorize('managePreProduction', $this->project);
        $this->resetValidation();

        $completeProject->finishPunchItem($this->project, $this->punchItemId ?? abort(409, __('Choose the item again. Reload the page.')), $this->punchDoneOn, Auth::user());

        $this->saved('punch-done', __('Repair verified.'));
    }

    private function saved(string $modal, string $message): void
    {
        unset($this->project, $this->steps, $this->punchItems, $this->mayChange);

        $this->dispatch('project-completion-changed');

        Flux::modal($modal)->close();
        Flux::toast(variant: 'success', text: $message);
    }
}; ?>

<div id="project-step-completion" class="production-card flex scroll-mt-20 flex-col gap-5" data-test="project-completion">
    @php
        $project = $this->project;
        $latest = fn (string $kind): ?ProjectCompletionStep => $this->steps->where('kind', $kind)->last();
        $inspection = $latest(ProjectCompletionStep::KIND_INSPECTION);
        $walkthrough = $latest(ProjectCompletionStep::KIND_WALKTHROUGH);
        $signoff = $latest(ProjectCompletionStep::KIND_SIGNOFF);
        $notSatisfied = $this->steps->where('kind', ProjectCompletionStep::KIND_NOT_SATISFIED);
        $openPunch = $this->punchItems->reject(fn (PunchItem $item): bool => $item->isDone())->count();
        $verifier = $project->production_manager_name
            ? __(':name verifies it', ['name' => $project->production_manager_name])
            : __('Verification owner unassigned');
        $mayChange = $this->mayChange;
    @endphp

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="production-title">{{ __('Completion') }}</h2>
            <flux:subheading>{{ __('The internal inspection, then the customer walkthrough and any punch list, then the customer\'s signoff.') }}</flux:subheading>
        </div>

        @if ($signoff !== null)
            <flux:badge color="emerald" data-test="completion-signed-off">{{ __('Signed off') }}</flux:badge>
        @endif
    </div>

    <flux:error name="completion" />

    <nav aria-label="{{ __('Completion steps') }}" class="grid gap-2 sm:grid-cols-3">
        @foreach ([
            ['inspection', __('Internal inspection'), $inspection],
            ['walkthrough', __('Customer walkthrough'), $walkthrough],
            ['signoff', __('Signoff'), $signoff],
        ] as [$key, $label, $record])
            <a href="#completion-{{ $key }}" class="flex items-center gap-2 rounded-lg bg-ink/[0.035] p-3 font-medium hover:text-wall-teal hover:underline">
                @if ($record)
                    <flux:icon.check-circle class="size-5 shrink-0 text-emerald-700" />
                    <span class="sr-only">{{ __('Done') }}</span>
                @else
                    <span class="grid size-5 shrink-0 place-items-center rounded-full border border-zinc-300 bg-card text-xs">{{ $loop->iteration }}</span>
                @endif
                {{ $label }}
            </a>
        @endforeach
    </nav>
    <ol class="flex flex-col divide-y divide-zinc-200">
        <li id="completion-inspection" class="flex scroll-mt-20 flex-wrap items-start justify-between gap-3 py-3 first:pt-0" data-test="completion-inspection">
            <div class="flex min-w-0 flex-1 flex-col">
                <span class="font-semibold text-ink">{{ __('1. Internal inspection') }}</span>
                <span class="text-sm text-zinc-700">{{ $inspection === null ? __('Not done yet.') : __('Done on :day by :name.', ['day' => $inspection->day->format('M j, Y'), 'name' => $inspection->person]) }}</span>
            </div>
            @if ($mayChange && $inspection === null)
                <div @if (request()->integer('start_inspection') === $project->id) wire:init="openStep('inspection')" @endif>
                    <flux:button size="sm" variant="primary" wire:click="openStep('inspection')" data-test="record-inspection">{{ __('Record internal inspection') }}</flux:button>
                </div>
            @endif
        </li>

        <li id="completion-walkthrough" class="flex scroll-mt-20 flex-col gap-2 py-3" data-test="completion-walkthrough">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex min-w-0 flex-1 flex-col">
                    <span class="font-semibold text-ink">{{ __('2. Customer walkthrough') }}</span>
                    <span class="text-sm text-zinc-700">
                        {{ $walkthrough === null ? __('Not done yet.') : __('Done on :day, conducted by :name.', ['day' => $walkthrough->day->format('M j, Y'), 'name' => $walkthrough->person.($walkthrough->subcontractor !== null ? ' ('.$walkthrough->subcontractor->business_name.')' : '')]) }}
                    </span>
                </div>
                @if ($mayChange && $inspection !== null && $walkthrough === null)
                    <flux:button size="sm" variant="primary" wire:click="openStep('walkthrough')" data-test="record-walkthrough">{{ __('Walkthrough done') }}</flux:button>
                @endif
            </div>

            @if ($walkthrough !== null)
                <div class="flex flex-col gap-2 rounded-lg bg-zinc-50 p-3" data-test="punch-list">
                    <div class="flex items-center justify-between gap-3">
                        <span class="text-sm font-medium text-zinc-500">{{ __('Punch list') }}</span>
                        @if ($mayChange)
                            <flux:button size="sm" icon="plus" wire:click="openPunch" data-test="add-punch-item">{{ __('Add') }}</flux:button>
                        @endif
                    </div>
                    @forelse ($this->punchItems as $item)
                        <div id="punch-item-{{ $item->id }}" wire:key="punch-{{ $item->id }}" class="flex scroll-mt-20 flex-col gap-2 border-b border-zinc-200 pb-2 last:border-b-0 last:pb-0" data-test="punch-item">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 text-sm">
                                    <p class="font-medium text-ink">{{ $item->description }}</p>
                                    <p class="text-zinc-700">
                                        @if ($item->fixer === PunchItem::FIXER_BANANA)
                                            {{ __('Banana fixes it') }}
                                        @elseif ($item->subcontractor !== null)
                                            {{ __(':name fixes it', ['name' => $item->subcontractor->business_name]) }}
                                        @else
                                            {{ __('Repair crew not recorded') }}
                                            @if ($this->repairCrews->containsOneItem())
                                                · {{ __(':name is the only awarded crew', ['name' => $this->repairCrews->sole()->business_name]) }}
                                            @endif
                                        @endif
                                    </p>
                                    <p class="text-zinc-700">
                                        @if ($item->isDone())
                                            {{ $item->done_by_name ? __('Verified by :name on :day', ['name' => $item->done_by_name, 'day' => $item->done_on->format('M j, Y')]) : __('Verified on :day', ['day' => $item->done_on->format('M j, Y')]) }}
                                        @else
                                            {{ $verifier }}
                                        @endif
                                    </p>
                                </div>
                                @if ($mayChange && ! $item->isDone())
                                    <flux:button size="sm" wire:click="openPunchDone({{ $item->id }})" data-test="punch-done">{{ __('Mark repair verified') }}</flux:button>
                                @endif
                            </div>
                            {{-- What was found, and it fixed (slice 16, step 16c). --}}
                            <livewire:pages::projects.photos :attachable="$item" :journey-account-id="$journeyAccountId" :key="'photos-punch-'.$item->id" />
                        </div>
                    @empty
                        <flux:text class="text-sm" data-test="punch-none">{{ __('Nothing to touch up.') }}</flux:text>
                    @endforelse
                </div>

                {{-- Photos taken at the walkthrough (slice 16, step 16c). --}}
                <livewire:pages::projects.photos :attachable="$project" title="Walkthrough photos" :journey-account-id="$journeyAccountId" :key="'photos-walkthrough-'.$project->id" />
            @endif
        </li>

        <li id="completion-signoff" class="flex scroll-mt-20 flex-col gap-1 py-3 last:pb-0" data-test="completion-signoff">
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="flex min-w-0 flex-1 flex-col">
                    <span class="font-semibold text-ink">{{ __('3. Customer signoff') }}</span>
                    <span class="text-sm text-zinc-700">
                        {{ $signoff === null ? __('Not signed off yet.') : __(':name signed off :how on :day, 100% satisfied.', ['name' => $signoff->person, 'how' => mb_strtolower(__($signoff->method?->label() ?? '')), 'day' => $signoff->day->format('M j, Y')]) }}
                    </span>
                </div>
                @if ($mayChange && $walkthrough !== null)
                    <flux:button size="sm" variant="primary" wire:click="openStep('signoff')" :disabled="$openPunch > 0" data-test="record-signoff">{{ __('Customer signoff') }}</flux:button>
                @endif
            </div>
            @if ($mayChange && $walkthrough !== null && $openPunch > 0)
                <flux:text class="text-sm" data-test="signoff-waits">{{ trans_choice(':count punch item is still open.|:count punch items are still open.', $openPunch) }}</flux:text>
            @endif
            @foreach ($signoff?->signedSheets ?? [] as $sheet)
                <a wire:key="signed-sheet-{{ $sheet->id }}" href="{{ route('attachments.open', $sheet) }}" target="_blank" rel="noopener" class="text-sm font-medium text-ink underline decoration-zinc-300 underline-offset-2 hover:decoration-ink" data-test="signed-sheet">{{ __('Signed walkthrough sheet: :name', ['name' => $sheet->original_name]) }}</a>
            @endforeach
            @foreach ($notSatisfied as $step)
                <span wire:key="not-satisfied-{{ $step->id }}" class="text-sm text-amber-700" data-test="completion-not-satisfied">{{ __(':name was not fully satisfied on :day: ":note"', ['name' => $step->person, 'day' => $step->day->format('M j, Y'), 'note' => $step->note]) }}</span>
            @endforeach
        </li>
    </ol>

    @if ($project->production_state === ProjectProductionState::SignedOff)
        @php
            $billing = Payments::for($project);
            $handoff = \App\Support\Projects\JobJourneyStep::financeHandoff($project, $billing->final() !== null);
            $costingStep = \App\Support\Projects\JobJourneyStep::costingStep($project, Auth::user(), $billing);
        @endphp
        @if ($handoff !== null)
            @if ($journeyAccountId !== null)
                <x-project.finance-handoff :queue="$queueContext" :handoff="$handoff" :project="$project" />
            @endif
        @else
            <div class="flex flex-col items-start gap-2 rounded-xl border border-zinc-200 p-4" data-test="project-closeout">
                <flux:heading level="3">{{ __('After signoff') }}</flux:heading>
                @if ($costingStep !== null)
                    <flux:text>
                        {{ $costingStep['owner'] }} ·
                        @if ($costingStep['url'] !== null)
                            <flux:link :href="ProjectQueueReturn::carry($costingStep['url'], $queueContext)" wire:navigate>{{ $costingStep['action'] }}</flux:link>
                        @else
                            {{ $costingStep['action'] }}
                        @endif
                    </flux:text>
                @elseif ($project->latestCostingStep?->kind === \App\Support\Projects\JobCosting::CLOSED)
                    <flux:text>{{ __('Financially closed') }}</flux:text>
                @endif
                <flux:text>{{ $billing->final() === null ? __('Finance at :location reviews the final invoice.', ['location' => $project->location->name]) : __('Final invoice: :state.', ['state' => __($billing->stateLabel())]) }}</flux:text>
                @can('recordPayments', $project)
                    <flux:link :href="\App\Support\Projects\JobJourneyStep::paymentsUrl($project, $billing->final(), $queueContext)" wire:navigate>{{ __('Review billing for this job') }}</flux:link>
                @endcan
            </div>
        @endif
        @can('openWarranty', $project)
            <flux:link :href="\App\Support\Projects\JobJourneyStep::panelUrl($project, 'warranty', $queueContext)" wire:navigate>{{ __('View or report a warranty concern') }}</flux:link>
        @endcan
    @endif

    @can('managePreProduction', $project)
        <flux:modal name="completion-step" class="w-full max-w-lg">
            <form wire:submit="saveStep" @class(['flex flex-col gap-5', 'h-[min(44rem,calc(100dvh-6rem))]' => $stepKind === 'signoff'])>
                <div @class(['flex flex-col gap-5', 'min-h-0 flex-1 overflow-y-auto px-1 py-1' => $stepKind === 'signoff'])>
                    <flux:error name="completion" />

                    <flux:heading size="lg">
                        {{ match ($stepKind) { 'walkthrough' => __('Customer walkthrough done'), 'signoff' => __('Customer signoff'), default => __('Internal inspection done') } }}
                    </flux:heading>

                    @if ($stepKind === 'walkthrough' && $this->jobSubcontractors->isNotEmpty())
                        <flux:select wire:model.live="walkthroughSubcontractorId" :label="__('Conducted by')" data-test="walkthrough-conductor">
                            <flux:select.option value="">{{ __('The Production Manager') }}</flux:select.option>
                            @foreach ($this->jobSubcontractors as $subcontractor)
                                @php
                                    $record = TrackRecord::for($subcontractor);
                                @endphp
                                {{-- Whether they meet the plan's bar is shown, not enforced: the Production Manager decides (6.8). --}}
                                <flux:select.option :value="$subcontractor->id" wire:key="walkthrough-sub-{{ $subcontractor->id }}">{{ $subcontractor->business_name }} &middot; {{ $record->meetsTheBar() ? __('meets the bar') : $record->words() }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif

                    <flux:input wire:model="completionPerson" maxlength="120" :label="$stepKind === 'signoff' ? __('Who gave the response?') : __('Who')" data-test="completion-person" />

                    @if ($stepKind === 'signoff')
                        <flux:select wire:model="signoffMethod" :label="__('How did they respond?')" data-test="signoff-method">
                            <flux:select.option value="">{{ __('Choose a method') }}</flux:select.option>
                            @foreach (ColorApprovalMethod::cases() as $method)
                                <flux:select.option :value="$method->value" wire:key="signoff-method-{{ $method->value }}">{{ __($method->label()) }}</flux:select.option>
                            @endforeach
                        </flux:select>

                        <flux:radio.group wire:model="signoffResponse" :label="__('What did the homeowner say?')" data-test="signoff-response">
                            <flux:radio value="satisfied" :label="__('They are 100% satisfied')" />
                            <flux:radio value="concerns" :label="__('They still have concerns')" />
                        </flux:radio.group>
                    @endif

                    <flux:input wire:model="completionDay" type="date" :label="__('Day')" class="max-w-52" data-test="completion-day" />

                    {{-- Required in person, asked for otherwise (slice 45, step 45b; decision 244). --}}
                    @if ($stepKind === 'signoff')
                        <div x-cloak x-show="$wire.signoffResponse === 'satisfied'" class="flex flex-col gap-2" data-test="signed-sheet-field">
                            <flux:field>
                                <flux:label>
                                    <span x-show="$wire.signoffMethod === 'in_person'">{{ __('The walkthrough sheet they signed (required)') }}</span>
                                    <span x-show="$wire.signoffMethod !== 'in_person'">{{ __('The walkthrough sheet they signed, if there is one') }}</span>
                                </flux:label>
                                <flux:description>{{ __('A photo (JPEG, PNG or HEIC) or a PDF, up to 20 MB.') }}</flux:description>
                                <flux:input type="file" wire:model="signedSheet" accept=".pdf,.jpg,.jpeg,.png,.heic,application/pdf,image/jpeg,image/png,image/heic" data-test="signed-sheet-file" />
                                <flux:error name="signedSheet" />
                            </flux:field>
                            <flux:text size="sm" wire:loading wire:target="signedSheet">{{ __('Uploading...') }}</flux:text>
                            <flux:error name="attachment" />
                        </div>
                    @endif

                    <flux:field>
                        <flux:label>
                            @if ($stepKind === 'signoff')
                                <span x-show="$wire.signoffResponse === 'concerns'">{{ __('What they are not satisfied with (required)') }}</span>
                                <span x-show="$wire.signoffResponse !== 'concerns'">{{ __('Note (optional)') }}</span>
                            @else
                                {{ __('Note (optional)') }}
                            @endif
                        </flux:label>
                        <flux:textarea wire:model="completionNote" rows="2" data-test="completion-note" />
                        <flux:error name="completionNote" />
                    </flux:field>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="signedSheet" data-test="save-completion-step">{{ __('Record') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="punch-item" class="w-full max-w-lg">
            <form wire:submit="savePunch" class="flex flex-col gap-5">
                <flux:error name="completion" />
                <flux:heading size="lg">{{ __('Add to the punch list') }}</flux:heading>

                <flux:textarea wire:model="punchDescription" rows="2" maxlength="{{ PunchItem::DESCRIPTION_LENGTH }}" :label="__('What needs touching up')" data-test="punch-description" />

                <flux:radio.group wire:model="punchFixer" :label="__('Who fixes it')" data-test="punch-fixer">
                    @foreach ($this->repairCrews as $crew)
                        <flux:radio :value="(string) $crew->id" :label="$crew->business_name" wire:key="punch-crew-{{ $crew->id }}" />
                    @endforeach
                    <flux:radio :value="PunchItem::FIXER_BANANA" :label="__('Banana')" />
                </flux:radio.group>
                <flux:text>{{ $verifier }}</flux:text>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>

                    <flux:button type="submit" variant="primary" data-test="save-punch-item">{{ __('Add') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <x-confirmation-modal
            name="punch-done"
            :title="__('Verify repair')"
            :description="$this->punchItems->firstWhere('id', $punchItemId)?->description ?? ''"
            action="savePunchDone"
            :confirm-label="__('Mark repair verified')"
            confirm-variant="primary"
            error="completion"
        >
            <flux:text>{{ __('Verifying as :name', ['name' => Auth::user()->name]) }}</flux:text>
            <flux:input wire:model="punchDoneOn" type="date" :label="__('Day you verified the repair')" class="max-w-52" data-test="punch-done-on" />
        </x-confirmation-modal>
    @endcan
</div>
