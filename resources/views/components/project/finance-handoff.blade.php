@props(['handoff', 'project', 'queue' => []])

<section id="project-step-finance" aria-labelledby="finance-handoff-heading" class="flex scroll-mt-20 flex-col gap-2 rounded-xl border border-zinc-200 bg-card p-4">
    <flux:heading id="finance-handoff-heading" level="3">{{ $handoff['action'] }}</flux:heading>
    <flux:text>{{ __('Owner · :owner', ['owner' => $handoff['owner']]) }}</flux:text>
    <flux:text>{{ $handoff['detail'] }}</flux:text>
    @can('reconcileCosts', $project)
        <div class="flex flex-wrap gap-3">
            @can('recordPayments', $project)
                <flux:button size="sm" :href="\App\Support\Projects\JobJourneyStep::paymentsUrl($project, context: $queue)">{{ __('Review final invoice') }}</flux:button>
            @endcan
            @can('viewPayouts', $project)
                <flux:button size="sm" :href="\App\Support\Projects\JobJourneyStep::panelUrl($project, 'costing', $queue)">{{ __('Review costs for margin approval') }}</flux:button>
            @endcan
        </div>
    @endcan
</section>
