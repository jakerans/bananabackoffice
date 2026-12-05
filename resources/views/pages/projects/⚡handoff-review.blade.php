<?php

use App\Actions\Projects\TakeProject;
use App\Models\Project;
use App\Support\Projects\Payments;
use App\Support\Projects\ProjectQueueReturn;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Handoff review')] class extends Component {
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
    @php($project = $this->project)
    @if ($accountId === null)
        @php($back = ProjectQueueReturn::link($queueContext))
        @if ($back !== null)
            <flux:link :href="$back['url']" wire:navigate>{{ $back['label'] }}</flux:link>
        @endif
    @endif
    <div>
        <flux:heading :level="$accountId === null ? 1 : 2" size="lg">{{ __('Handoff from :name', ['name' => $project->handoff?->completed_by_name ?? $project->salesperson_name ?? __('Sales')]) }}</flux:heading>
        <flux:text>{{ $project->account->display_name }} · {{ $project->title }} · {{ $project->location->name }}</flux:text>
    </div>
    @if ($project->awaiting_deposit)
        <flux:callout icon="clock">
            <flux:callout.heading>{{ Payments::for($project)->depositHoldLabel() }}</flux:callout.heading>
            <flux:callout.text>{{ __('A Production Manager can take this job after Finance clears the deposit.') }}</flux:callout.text>
        </flux:callout>
    @endif
    <div class="w-full"><x-project.signed-scope :project="$project" :expanded="true" /></div>
    <x-project.handoff-answers :handoff="$project->handoff" />
    <flux:error name="productionManagerId" />
    @can('take', $project)
        <flux:button variant="primary" wire:click="take" wire:loading.attr="disabled" data-test="take-project">{{ __('Take this job') }}</flux:button>
    @else
        @if ($project->production_manager_name !== null)
            <flux:text>{{ __('Production Manager: :name', ['name' => $project->production_manager_name]) }}</flux:text>
        @endif
    @endcan
    @if ($accountId !== null && Auth::user()->can('completeHandoff', $project))
        <flux:link :href="route('projects.handoff', $project)" wire:navigate>{{ __('Change the answers') }}</flux:link>
    @endif
</section>
