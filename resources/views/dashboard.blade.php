@inject('shell', \App\Support\Navigation\Shell::class)

@php
    $hasAccess = $shell->centers() !== [] || $shell->externalSurfaces() !== [];
    $context = $shell->locationContext();
    $queueUrl = $shell->shortcutUrl('marketing.call_center.queue');
    $work = $context === null ? null : new \App\Support\Attention\MyWorkToday(auth()->user(), $context);
    $tasks = $work?->tasks() ?? [];
    $crewStarts = $work?->upcomingCrewStarts() ?? [];
    $crewUpdates = $work?->updatedCrewsToday() ?? [];
@endphp

<x-layouts::app :title="__('Home')">
    <div class="mx-auto flex max-w-5xl flex-col gap-8">
        <header class="flex flex-col gap-2">
            <h1 class="font-nav text-3xl font-bold leading-tight text-ink">{{ __('My work today') }}</h1>

            <p class="text-base text-zinc-600">
                {{ auth()->user()->name }}
                @if ($context !== null)
                    <span class="text-zinc-400">&middot;</span>
                    {{ __('Working in :location', ['location' => $context->label()]) }}
                @endif
            </p>
        </header>

        @if ($context === null)
            @can(\App\Enums\Permission::ManageLocations)
                <flux:callout icon="map-pin" color="yellow" data-test="no-locations">
                    <flux:callout.heading>{{ __('Add your first location') }}</flux:callout.heading>
                    <flux:callout.text>
                        {{ __('Marketing, Sales, Production, Finance and Color Studio open once at least one operating location exists.') }}
                    </flux:callout.text>
                    <x-slot name="actions">
                        <flux:button :href="route('settings.locations')" variant="primary" size="sm" wire:navigate>
                            {{ __('Add a location') }}
                        </flux:button>
                    </x-slot>
                </flux:callout>
            @endcan
        @endif

        @if ($hasAccess)
            @if ($queueUrl !== null || auth()->user()->canAny([\App\Enums\Permission::SalesAccess, \App\Enums\Permission::ProductionAccess, \App\Enums\Permission::FinanceAccess]))
                <section aria-label="{{ __('Daily tasks and work lists') }}" class="flex flex-col gap-4 rounded-xl border border-zinc-200 bg-card p-5">
                    @if ($tasks !== [])
                        <h2 class="font-nav text-lg font-bold text-ink">{{ __('Next customer tasks') }}</h2>
                        <ul class="divide-y divide-zinc-200">
                            @foreach ($tasks as $task)
                                <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <div>
                                        <div class="font-semibold">
                                            @if ($task['customerUrl'] !== null)
                                                <flux:link :href="$task['customerUrl']" wire:navigate>{{ $task['customer'] }}</flux:link>
                                            @else
                                                {{ $task['customer'] }}
                                            @endif
                                        </div>
                                        <flux:text size="sm">{{ $task['detail'] }}</flux:text>
                                        @isset($task['status'])
                                            <p class="mt-1 text-sm font-medium text-ink">{{ $task['status'] }}</p>
                                        @endisset
                                    </div>
                                    <div class="flex flex-col items-start gap-2 sm:items-end">
                                        <flux:button size="sm" :variant="$loop->first ? 'primary' : 'outline'" :href="$task['url']" wire:navigate>{{ $task['action'] }}</flux:button>
                                        @foreach ($task['otherVisits'] ?? [] as $visit)
                                            <flux:button size="sm" :href="$visit['url']" wire:navigate>{{ $visit['action'] }} · {{ $visit['detail'] }}</flux:button>
                                        @endforeach
                                        @foreach ($task['callbacks'] ?? [] as $callback)
                                            <flux:link class="text-sm" :href="$callback['url']" wire:navigate>{{ $callback['label'] }}</flux:link>
                                        @endforeach
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if ($crewStarts !== [])
                        <section aria-label="{{ __('Upcoming crew starts') }}">
                            <h2 class="font-nav text-lg font-bold text-ink">{{ __('Upcoming crew starts') }}</h2>
                            <ul class="divide-y divide-zinc-200">
                                @foreach ($crewStarts as $start)
                                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                        <div>
                                            <span class="font-semibold text-ink">{{ $start['customer'] }}</span>
                                            <flux:text size="sm">{{ $start['package'] }} · {{ $start['location'] }}</flux:text>
                                        </div>
                                        <div class="flex flex-col items-start gap-1 sm:items-end">
                                            <span class="text-sm font-medium text-ink">{{ $start['date'] }}</span>
                                            <flux:link class="text-sm" :href="$start['url']" wire:navigate>{{ __('View scheduled work') }}</flux:link>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                    @if ($crewUpdates !== [])
                        <section aria-label="{{ __('Crew updates logged today') }}">
                            <h2 class="font-nav text-lg font-bold text-ink">{{ __('Crew updates logged today') }}</h2>
                            <ul class="divide-y divide-zinc-200">
                                @foreach ($crewUpdates as $update)
                                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                                        <div>
                                            <span class="font-semibold text-ink">{{ $update['customer'] }}</span>
                                            <flux:text size="sm">{{ $update['package'] }} · {{ __('Updated today by :name', ['name' => $update['author']]) }}</flux:text>
                                        </div>
                                        <flux:link class="text-sm" :href="$update['url']" wire:navigate>{{ __('View daily update') }}</flux:link>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @endif
                    <h2 class="font-nav text-lg font-bold text-ink">{{ __('Open a work list') }}</h2>
                    <div class="flex flex-wrap gap-2">
                        @if ($queueUrl !== null)
                            <flux:button :href="$queueUrl" wire:navigate>{{ __('Work the call queue') }}</flux:button>
                        @endif
                        @can(\App\Enums\Permission::SalesAccess)
                            <flux:button :href="route('sales.workspace')" wire:navigate>{{ __('Open today’s sales visits') }}</flux:button>
                        @endcan
                        @can(\App\Enums\Permission::ProductionAccess)
                            <flux:button :href="route('production.workspace', ['location' => $context?->location?->id])" wire:navigate>{{ __('Open production jobs') }}</flux:button>
                        @endcan
                        @can(\App\Enums\Permission::FinanceAccess)
                            <flux:button :href="route('finance.receivables', ['location' => $context?->location?->id])" wire:navigate>{{ __('Review customer receivables') }}</flux:button>
                            <flux:button :href="route('finance.job-costing', ['location' => $context?->location?->id])" wire:navigate>{{ __('Review job costs and close jobs') }}</flux:button>
                        @endcan
                        @can(\App\Enums\Permission::ManageLeads)
                            @can(\App\Enums\Permission::ViewAccounts)
                                <flux:button :href="route('customers', ['intake' => 1])" wire:navigate>{{ __('Find a customer or start an inquiry') }}</flux:button>
                            @endcan
                        @endcan
                    </div>
                </section>
            @endif

            {{-- The morning briefing (slice 26, step 26c), then Needs Attention (step 26b): the person's own items, then a manager's Locations. --}}
            <x-attention.briefing />

            {{-- The weekly scorecards the person owns (slice 27, step 27a). --}}
            <x-scorecards.due />

            <livewire:pages::attention.list scope="mine" />

            @can(\App\Enums\Permission::CompanyOverviewAccess)
                <flux:link :href="route('company.needs_attention')" wire:navigate class="-mt-4 text-sm" data-test="attention-company-link">{{ __('See everything that needs attention, company-wide') }}</flux:link>
            @else
                @if (auth()->user()->locationsWhere(\App\Enums\Permission::ManageProjects)->isNotEmpty())
                    <livewire:pages::attention.list scope="locations" />
                @endif
            @endcan
        @else
            {{-- Signed in, but nothing has been granted. This is not an error and is not "coming soon". --}}
            <div class="flex flex-col items-center gap-3 rounded-xl border border-dashed border-zinc-300 bg-card px-6 py-12 text-center" data-test="no-access">
                <x-app-logo-icon class="h-12 w-auto" />
                <h2 class="font-nav text-lg font-bold text-ink">{{ __('No access assigned yet') }}</h2>
                <p class="max-w-md text-sm text-zinc-600">
                    {{ __('Your account is active, but it has not been given access to any center or location. Please ask an administrator to set up your access.') }}
                </p>
            </div>
        @endif
    </div>
</x-layouts::app>
