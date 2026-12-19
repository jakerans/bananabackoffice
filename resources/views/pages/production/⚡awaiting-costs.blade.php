<?php

use App\Models\Project;
use App\Support\Access\CurrentLocation;
use App\Support\Attention\MyWorkToday;
use App\Support\Projects\JobJourneyStep;
use App\Support\Projects\ProjectQueueReturn;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

return new #[Title('Jobs awaiting costs')] class extends Component
{
    use WithPagination;

    /** @return LengthAwarePaginator<int, Project> */
    #[Computed]
    public function jobs(): LengthAwarePaginator
    {
        $viewer = Auth::user();
        $context = app(CurrentLocation::class)->context($viewer);
        abort_if($context === null, 403);

        return (new MyWorkToday($viewer, $context))->awaitingCosts()
            ->with(['account', 'location', 'latestCostingStep', 'workPackages'])
            ->orderBy('sold_at')->orderBy('id')->paginate(25);
    }
};
?>

<div class="flex flex-col gap-4">
    <flux:link :href="route('dashboard')" wire:navigate>{{ __('Back to Home') }}</flux:link>
    <flux:heading size="xl" level="1">{{ __('Jobs awaiting costs') }}</flux:heading>
    <flux:text>{{ __('Signed-off jobs assigned to you for cost submission.') }}</flux:text>
    <ul class="divide-y divide-zinc-200">
        @forelse ($this->jobs as $job)
            @php($step = JobJourneyStep::costingStep($job, auth()->user()))
            <li wire:key="costing-job-{{ $job->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                <div>
                    <p class="font-semibold text-ink">{{ $job->customerAndJobNumber() }}</p>
                    <flux:text>{{ $job->title }} · {{ $job->location->name }}</flux:text>
                </div>
                @if ($step !== null && $step['url'] !== null)
                    <flux:button :href="ProjectQueueReturn::carry($step['url'], ['queue' => 'awaiting-costs'])" wire:navigate>{{ $step['action'] }}</flux:button>
                @endif
            </li>
        @empty
            <li>{{ __('You have no jobs awaiting costs in this location selection.') }}</li>
        @endforelse
    </ul>
    {{ $this->jobs->links() }}
</div>
