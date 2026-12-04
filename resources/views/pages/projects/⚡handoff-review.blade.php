<?php

use App\Actions\Projects\TakeProject;
use App\Models\Project;
use App\Support\Projects\ProjectQueueReturn;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public int $projectId;

    #[Locked]
    public int $accountId;

    /** @var array<string, string> */
    #[Locked]
    public array $queueContext = [];

    /** @param array<string, string> $queueContext */
    public function mount(Project $project, int $accountId, array $queueContext = []): void
    {
        $this->projectId = $project->id;
        $this->accountId = $accountId;
        $this->queueContext = ProjectQueueReturn::parameters($queueContext, Auth::user());
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->visibleOnJourneyTo(Auth::user())->standing()
            ->where('account_id', $this->accountId)->whereHas('handoff')
            ->with(['account', 'location', 'handoff', 'proposal.agreement'])->findOrFail($this->projectId);
    }

    public function take(TakeProject $takeProject): void
    {
        $project = $this->project;
        $takeProject->handle($project, Auth::user());
        Flux::toast(variant: 'success', text: __('You are now the Production Manager for :customer.', ['customer' => $project->account->display_name]));
        $this->redirect(route('customers.journey', ['account' => $this->accountId, 'project' => $project->id, 'stage' => 'production', ...$this->queueContext]).'#project-step-welcome', navigate: true);
    }
}; ?>

<section id="production-handoff-review" class="flex scroll-mt-20 flex-col items-start gap-5 rounded-xl border border-zinc-200 bg-card p-5" data-test="handoff-review">
    @php($project = $this->project)
    <div>
        <flux:heading level="2" size="lg">{{ __('Handoff from Sales') }}</flux:heading>
        <flux:text>{{ $project->account->display_name }} · {{ $project->title }} · {{ $project->location->name }}</flux:text>
    </div>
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
    @can('completeHandoff', $project)
        <flux:link :href="route('projects.handoff', $project)" wire:navigate>{{ __('Change the answers') }}</flux:link>
    @endcan
</section>
