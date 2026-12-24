<?php

use App\Actions\Projects\CompleteProjectHandoff;
use App\Actions\Projects\SaveHandoffDraft;
use App\Enums\HandoffColors;
use App\Models\Project;
use App\Models\ProjectHandoff;
use App\Support\Projects\HandoffDraft;
use App\Support\Projects\ProjectQueueReturn;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The Sales-to-Production handoff for a Project
 * (docs/slice-8-projects-plan.md, step 8b; decisions 130 and 132): the
 * questions the salesperson has to answer so the Production Manager is not
 * left guessing. Production cannot take the Project until they are answered.
 *
 * For the salesperson who sold it, or a manager where the Project is. Made to
 * be filled in on a phone. The questions are fixed for this first version.
 */
return new #[Title('Handoff to Production')] class extends Component {
    #[Locked]
    public int $projectId;

    #[Locked]
    public string $revision;

    #[Locked]
    public bool $editing;

    private bool $savedDraftThisRequest = false;

    /** @var array<string, string> The answers, by question. */
    public array $handoff = [
        'includedScope' => '',
        'exclusions' => '',
        'promises' => '',
        'timing' => '',
        'access' => '',
        'colorsStatus' => '',
        'colorsDetails' => '',
        'conditionPrep' => '',
        'customerPriorities' => '',
        'otherNotes' => '',
        'companyCamUrl' => '',
    ];

    /** @var list<string> The answers started from the estimate and discovery, to be checked. */
    #[Locked]
    public array $prefilled = [];

    #[Locked]
    public ?int $journeyAccountId = null;

    #[Locked]
    public bool $showReturnLinks = false;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    /** @param array<string, string> $queueContext */
    public function mount(Project $project, ?int $journeyAccountId = null, array $queueContext = [], bool $showReturnLinks = false): void
    {
        $this->authorize('completeHandoff', $project);

        $this->projectId = $project->id;
        $this->showReturnLinks = $showReturnLinks;
        $this->journeyAccountId = $journeyAccountId;
        $this->queueContext = ProjectQueueReturn::parameters($journeyAccountId === null ? request()->query() : $queueContext, Auth::user());

        $saved = $project->handoff;
        $this->editing = $saved !== null;
        $this->revision = HandoffDraft::revision($project);

        // Started from the option signed for and from discovery; checked and saved by the salesperson (slice 34, step 34b; decision 212).
        if ($saved === null) {
            $draft = HandoffDraft::for($project);
            $this->handoff = [...$this->handoff, ...$draft];
            $this->prefilled = array_keys(array_filter($draft, fn (string $answer): bool => $answer !== ''));

            // Picked up where it was left: what was typed before is kept as it was typed (slice 41).
            if ($project->handoff_draft !== null) {
                $this->handoff = [...$this->handoff, ...array_intersect_key(array_map(strval(...), $project->handoff_draft), $this->handoff)];
                $this->prefilled = [];
            }
        }

        if ($saved !== null) {
            foreach (ProjectHandoff::TEXT_ANSWERS as $question => $column) {
                $this->handoff[$question] = (string) $saved->getAttribute($column);
            }

            $this->handoff['colorsStatus'] = $saved->colors_status->value;
            $this->handoff['colorsDetails'] = (string) $saved->colors_details;
            $this->handoff['otherNotes'] = (string) $saved->other_notes;
            $this->handoff['companyCamUrl'] = (string) $saved->company_cam_url;
        }
    }

    public function hydrate(): void
    {
        $this->authorize('completeHandoff', $this->project);
        $this->queueContext = ProjectQueueReturn::parameters($this->queueContext, Auth::user());

        if ($this->journeyAccountId !== null) {
            $this->authorize('viewOnJourney', [$this->project, $this->journeyAccountId]);
        }
    }

    /**
     * An answer that was refused and has since been changed no longer shows
     * its refusal. Before the handoff is complete, every change is kept.
     */
    public function updated(string $property): void
    {
        $this->resetValidation($property);

        if (! $this->editing && str_starts_with($property, 'handoff.')) {
            $this->saveDraft();
        }
    }

    private function saveDraft(): void
    {
        if ($this->savedDraftThisRequest) {
            return;
        }

        $this->revision = app(SaveHandoffDraft::class)->handle($this->project, $this->handoff, Auth::user(), $this->revision) ?? abort(409);
        $this->savedDraftThisRequest = true;
        unset($this->project);
    }

    public function leave(bool $toCustomer = false): void
    {
        $this->authorize('completeHandoff', $this->project);
        if (! $this->editing) {
            $this->saveDraft();
            Flux::toast(variant: 'success', text: __('Draft saved. Return to this job to finish the handoff.'));
        }

        $back = ProjectQueueReturn::link($this->queueContext);
        if ($toCustomer) {
            $this->redirect($this->customerUrl(), navigate: true);
        } else {
            $this->redirect($back['url'] ?? $this->customerUrl(), navigate: true);
        }
    }

    private function customerUrl(): string
    {
        $project = $this->project;

        return route('customers.journey', ['account' => $project->account_id, 'lead' => Auth::user()->can('view', $project->lead) ? $project->lead_id : null, 'project' => $project, 'stage' => 'handoff', ...$this->queueContext]);
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->with(['location', 'account', 'property', 'proposal', 'handoff'])->findOrFail($this->projectId);
    }

    /**
     * Save the answers. The action checks them again and saves all or none.
     */
    public function save(CompleteProjectHandoff $completeProjectHandoff): void
    {
        $this->authorize('completeHandoff', $this->project);
        $this->resetValidation();

        $handoff = $completeProjectHandoff->handle($this->project, $this->handoff, Auth::user(), $this->revision);
        $project = $this->project->refresh();

        Flux::toast(variant: 'success', text: match (true) {
            ! $handoff->wasRecentlyCreated => __('Handoff answers saved.'),
            $project->awaiting_deposit => __('Handoff complete. Waiting for the deposit.'),
            default => __('Handoff complete. Production can take this project now.'),
        });

        $this->redirectRoute('customers.journey', [
            'account' => $project->account_id,
            'lead' => Auth::user()->can('view', $project->lead) ? $project->lead_id : null,
            'project' => $project->id,
            'stage' => $project->awaiting_deposit ? 'handoff' : 'production',
            ...$this->queueContext,
        ], navigate: true);
    }
}; ?>

<section class="mx-auto flex w-full max-w-2xl flex-col gap-6" data-test="project-handoff-form">
    @php
        $project = $this->project;
        $questions = [
            'includedScope' => [__('1. What exactly is included?'), __('Rooms, sides of the house, surfaces, coats.')],
            'exclusions' => [__('2. What is not included, that the customer might assume is?'), __('Write "None" if there is nothing.')],
            'promises' => [__('3. What did you promise the customer beyond the estimate?'), __('Dates, extras, touch-ups, a discount. Write "None" if there is nothing.')],
            'timing' => [__('4. When does the customer expect the work?'), __('Any date that must be hit or avoided.')],
            'access' => [__('5. Access'), __('Who will be home, gate or lockbox codes, parking, pets.')],
        ];
        $later = [
            'conditionPrep' => [__('7. Condition and prep'), __('Peeling, rot, repairs, heights, anything that will take longer than it looks.')],
            'customerPriorities' => [__('8. What matters most to this customer?'), __('Their priorities and expectations, from what they told you: wants, needs, budget, expectations and timeline.')],
        ];
    @endphp

    @if ($journeyAccountId === null || $showReturnLinks)
    <div class="flex flex-wrap gap-3">
        @if (($back = ProjectQueueReturn::link($queueContext)) !== null)
            <flux:link :href="$back['url']" wire:click.prevent="leave" class="text-sm">{{ $back['label'] }}</flux:link>
        @endif
        @if ($journeyAccountId === null)
            <flux:link :href="$this->customerUrl()" wire:click.prevent="leave(true)" class="text-sm">&larr; {{ __('Back to customer') }}</flux:link>
        @endif
    </div>
    @endif

    <div>
        <flux:heading size="xl" :level="$journeyAccountId === null ? 1 : 2">{{ $editing ? __('Change the handoff answers') : __('Handoff to Production') }}</flux:heading>
        <flux:subheading>
            @if ($editing)
                {{ __('Save to update the handoff. Previous answers stay in the job history.') }}
            @else
                {{ __('Answer questions 1–8. Write “None” where applicable. Questions 9 and 10 are optional.') }}
                {{ $project->awaiting_deposit
                    ? __('Finance can verify the deposit while you work. Production needs both the handoff and deposit clearance.')
                    : __('Complete the handoff so Production can take the job and call the customer.') }}
            @endif
        </flux:subheading>
    </div>

    <div class="rounded-xl border border-zinc-200 bg-card p-5" data-test="handoff-project">
        <div class="font-semibold text-ink">{{ $project->title }}</div>
        <div class="text-ink">{{ $project->customerAndJobNumber() }} &middot; {{ $project->property->summary() }}</div>
        <div class="text-sm text-zinc-700">{{ $project->proposal->name }} &middot; {{ __('Sold for :amount', ['amount' => $project->soldFor()]) }}</div>
        {{-- The Brand Ambassador package, corrected on the job until the handoff is complete (slice 21). --}}
        <div class="text-sm text-zinc-700" data-test="handoff-ambassador">
            {{ __('Brand Ambassador: :package', ['package' => $project->ambassadorPackage() === null ? __('No package recorded') : __($project->ambassadorPackage()->label())]) }}
        </div>
    </div>

    <x-project.signed-scope :project="$project" />

    @if ($prefilled !== [])
        <flux:callout icon="pencil-square" data-test="handoff-prefilled">
            <flux:callout.text>
                {{ __('Started for you: :answers. Review these answers before handing the job to Production.', ['answers' => implode(__(' and '), array_map(fn (string $name): string => match ($name) {
                    'includedScope' => __('what is included, from the option signed for'),
                    'exclusions' => __('the signed exclusions'),
                    'conditionPrep' => __('the signed preparation'),
                    default => __('what matters to the customer, from discovery'),
                }, $prefilled))]) }}
            </flux:callout.text>
        </flux:callout>
    @endif

    <form wire:submit="save" class="flex flex-col gap-6">
        <div class="flex flex-col gap-5 rounded-xl border border-zinc-200 bg-card p-5">
            @foreach ($questions as $name => [$label, $hint])
                <flux:textarea maxlength="{{ ProjectHandoff::ANSWER_LENGTH }}" wire:input.debounce.800ms="$refresh" wire:model="handoff.{{ $name }}" rows="3" :label="$label" :description="$hint" wire:key="handoff-{{ $name }}" data-test="handoff-{{ $name }}" />
            @endforeach

            <div class="flex flex-col gap-3" data-test="handoff-colors">
                <flux:radio.group wire:model.live="handoff.colorsStatus" :label="__('6. Colors')">
                    @foreach (HandoffColors::cases() as $option)
                        <flux:radio :value="$option->value" :label="__($option->label())" wire:key="handoff-colors-{{ $option->value }}" data-test="handoff-colors-{{ $option->value }}" />
                    @endforeach
                </flux:radio.group>

                @if ($handoff['colorsStatus'] === HandoffColors::Chosen->value)
                    <flux:textarea maxlength="{{ ProjectHandoff::ANSWER_LENGTH }}" wire:input.debounce.800ms="$refresh" wire:model="handoff.colorsDetails" rows="2" :label="__('Which colors?')" :description="__('By area, with the brand and sheen if you have them.')" data-test="handoff-colorsDetails" />
                @endif
            </div>

            @foreach ($later as $name => [$label, $hint])
                <flux:textarea maxlength="{{ ProjectHandoff::ANSWER_LENGTH }}" wire:input.debounce.800ms="$refresh" wire:model="handoff.{{ $name }}" rows="3" :label="$label" :description="$hint" wire:key="handoff-{{ $name }}" data-test="handoff-{{ $name }}" />
            @endforeach

            <flux:textarea maxlength="{{ ProjectHandoff::ANSWER_LENGTH }}" wire:input.debounce.800ms="$refresh" wire:model="handoff.otherNotes" rows="3" :label="__('9. Anything else Production should know? (optional)')" data-test="handoff-otherNotes" />

            <flux:input
                wire:input.debounce.800ms="$refresh" wire:model="handoff.companyCamUrl"
                type="url"
                inputmode="url"
                maxlength="{{ ProjectHandoff::URL_LENGTH }}"
                :label="__('10. CompanyCam walkthrough or project link (optional)')"
                :description="__('Paste a link the subcontractor can open. Use the walkthrough video link when available. This link becomes a QR code on the crew work order.')"
                placeholder="https://app.companycam.com/..."
                data-test="handoff-companyCamUrl"
            />
        </div>

        @if ($errors->has('handoffChanged'))
            <flux:callout color="amber" role="alert">
                <flux:callout.text>{{ $errors->first('handoffChanged') }}</flux:callout.text>
                <flux:link :href="route('projects.handoff', ['project' => $project, ...$queueContext])">{{ __('Reopen handoff') }}</flux:link>
            </flux:callout>
        @elseif (! $editing)
            <flux:text size="sm" class="text-end" data-test="handoff-draft-saved">
                @if ($project->handoff_draft_saved_at === null)
                    {{ __('Your answers are saved as you type. You can leave and come back.') }}
                @else
                    {{ __('Saved as you type. Last saved') }} <x-local-time :at="$project->handoff_draft_saved_at" />
                @endif
            </flux:text>
        @endif

        <div class="flex flex-wrap justify-end gap-2">
            @if ($editing)
                <flux:button :href="$this->customerUrl()" wire:navigate variant="ghost">{{ __('Cancel') }}</flux:button>
            @else
                <flux:button type="button" wire:click="leave" data-test="handoff-leave">{{ __('Save draft and leave') }}</flux:button>
            @endif
            <flux:button type="submit" variant="primary" data-test="handoff-submit">{{ $editing ? __('Save') : __('Complete the handoff') }}</flux:button>
        </div>
    </form>
</section>
