<?php

use App\Actions\Projects\TakeProject;
use App\Models\Project;
use App\Support\Projects\HandoffReview;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

return new #[Title('Handoff review')] class extends Component {
    #[Locked]
    public int $projectId;

    #[Locked]
    public ?int $accountId = null;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    /** @param array<string, string> $queueContext */
    public function mount(Project $project, ?int $accountId = null, array $queueContext = []): void
    {
        $this->projectId = $project->id;
        $this->accountId = $accountId;
        $this->queueContext = ProjectQueueReturn::parameters($accountId === null ? request()->query() + ['queue' => 'home'] : $queueContext, Auth::user());
    }

    #[Computed]
    public function project(): Project
    {
        $project = Project::query()->standing()->whereHas('handoff')
            ->when($this->accountId !== null, fn ($jobs) => $jobs->where('account_id', $this->accountId)->visibleOnJourneyTo(Auth::user()))
            ->with(['account', 'location', 'handoff', 'proposal.agreement'])->findOrFail($this->projectId);

        if ($this->accountId === null) {
            $this->authorize('reviewUnclaimedHandoff', $project);
        }

        return $project;
    }

    public function take(TakeProject $takeProject): void
    {
        $project = $this->project;
        $takeProject->handle($project, Auth::user());
        Flux::toast(variant: 'success', text: __('You are now the Production Manager for :customer.', ['customer' => $project->account->display_name]));
        $this->redirect(route('customers.journey', ['account' => $project->account_id, 'project' => $project->id, 'stage' => 'production', ...$this->queueContext]).'#project-step-welcome', navigate: true);
    }
}; ?>

<section id="production-handoff-review" class="flex scroll-mt-20 flex-col items-start gap-5 rounded-xl border border-zinc-200 bg-card p-5" data-test="handoff-review">
    @php
        $project = $this->project;
        $signed = $project->proposal->agreement?->details ?? [];
        $signedPrep = $signed['scope']['preparation'] ?? null;
        $salesNotes = HandoffReview::salesNotes($project->handoff, $signed);
    @endphp
    @if ($accountId === null)
        @php($back = ProjectQueueReturn::link($queueContext))
        @if ($back !== null)
            <flux:link :href="$back['url']" wire:navigate>{{ $back['label'] }}</flux:link>
        @endif
    @endif
    <div>
        <flux:heading :level="$accountId === null ? 1 : 2" size="lg">{{ __('Handoff from :name', ['name' => $project->handoff?->completed_by_name ?? $project->salesperson_name ?? __('Sales')]) }}</flux:heading>
        <flux:text>{{ $project->customerAndJobNumber() }} · {{ $project->title }} · {{ $project->location->name }}</flux:text>
    </div>
    @if ($project->awaiting_deposit)
        <div class="flex w-full min-w-0 items-start gap-3 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-ink">
            <flux:icon.clock class="size-5 shrink-0" />
            <div class="min-w-0 flex-1 space-y-1 wrap-anywhere">
                <p class="font-semibold">{{ Payments::for($project)->depositHoldLabel() }}</p>
                <p>{{ __('Review the scope now. A Production Manager can take this job after Finance clears the deposit. Look for “Ready to take” on Home.') }}</p>
            </div>
        </div>
    @elseif (Auth::user()->can('take', $project))
        <div class="w-full space-y-1 rounded-lg border-s-4 border-wall-teal bg-zinc-50 p-3 text-sm text-ink">
            <p class="font-semibold">{{ __('Taking this job makes you its Production Manager.') }}</p>
            <p>{{ __('Review the scope and crew notes below. Once you take the job, make the welcome call.') }}</p>
            <flux:link href="#claim-project">{{ __('Jump to “Take this job”') }}</flux:link>
        </div>
    @endif
    <div class="w-full"><x-project.signed-scope :project="$project" :for-review="true" /></div>
    <section class="w-full space-y-2">
        <flux:heading :level="$accountId === null ? 2 : 3">{{ __('Crew prep') }}</flux:heading>
        <dl class="space-y-2">
            @if (filled($signedPrep))
                <div>
                    <dt class="text-sm text-zinc-600">{{ __('From the signed agreement') }}</dt>
                    <dd class="whitespace-pre-line break-words text-ink">{{ $signedPrep }}</dd>
                </div>
            @endif
            @if ($salesNotes['condition_prep'] !== null)
                <div>
                    <dt class="text-sm font-medium text-ink">{{ __('From Sales') }}</dt>
                    <dd class="whitespace-pre-line break-words text-ink">{{ $salesNotes['condition_prep'] }}</dd>
                </div>
            @endif
        </dl>
    </section>
    <section class="w-full space-y-3 border-t border-zinc-200 pt-4">
        <flux:heading :level="$accountId === null ? 2 : 3">{{ __('Sales handoff notes') }}</flux:heading>
        <x-project.handoff-answers :handoff="$project->handoff" :sales-notes="$salesNotes" />
    </section>
    <flux:error name="productionManagerId" />
    @can('take', $project)
        <flux:button id="claim-project" class="scroll-mt-20" variant="primary" wire:click="take" wire:loading.attr="disabled" data-test="take-project">{{ __('Take this job') }}</flux:button>
    @else
        @if ($project->production_manager_name !== null)
            <flux:text>{{ __('Production Manager: :name', ['name' => $project->production_manager_name]) }}</flux:text>
        @endif
    @endcan
    @if ($accountId !== null && Auth::user()->can('completeHandoff', $project))
        <flux:link :href="route('projects.handoff', ['project' => $project, ...$queueContext])" wire:navigate>{{ __('Change the answers') }}</flux:link>
    @endif
</section>
