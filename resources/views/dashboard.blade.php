@inject('shell', \App\Support\Navigation\Shell::class)

@php
    $hasAccess = $shell->centers() !== [] || $shell->externalSurfaces() !== [];
    $context = $shell->locationContext();
    $queueUrl = $shell->shortcutUrl('marketing.call_center.queue');
    $user = auth()->user();
    $local = now(\App\Support\Queue\CallingHours::timezoneFor($context?->location));
    $greeting = match (true) {
        $local->hour < 12 => __('Good morning, :name', ['name' => Str::before($user->name, ' ')]),
        $local->hour < 18 => __('Good afternoon, :name', ['name' => Str::before($user->name, ' ')]),
        default => __('Good evening, :name', ['name' => Str::before($user->name, ' ')]),
    };
    $dailyWork = $queueUrl !== null || $user->canAny([\App\Enums\Permission::SalesAccess, \App\Enums\Permission::ProductionAccess, \App\Enums\Permission::FinanceAccess]);
@endphp

<x-layouts::app :title="__('Home')">
    <div class="mx-auto flex max-w-7xl flex-col gap-5">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="min-w-0 wrap-anywhere">
                <h1 class="font-nav text-2xl font-bold tracking-tight text-ink sm:text-3xl">{{ $greeting }}</h1>
                <p class="mt-1 text-sm text-zinc-600">
                    <time datetime="{{ $local->toDateString() }}">{{ $local->translatedFormat('l, F j, Y') }}</time>
                    @if ($context !== null)
                        <span class="sr-only">{{ __('Working in :location', ['location' => $context->label()]) }}</span>
                    @endif
                </p>
            </div>
            @if ($context !== null)
                @can('create', \App\Models\Lead::class)
                    <flux:button variant="primary" icon="plus" :href="route('leads.create')" wire:navigate>{{ __('New lead') }}</flux:button>
                @endcan
            @endif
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
            @if ($dailyWork)
                <livewire:pages::attention.daily-work />
            @else
                <h2 class="font-nav text-lg font-semibold text-ink">{{ __('My work today') }}</h2>
                <x-attention.briefing />
            @endif

            <div class="flex flex-wrap gap-2 empty:hidden">
                @if ($user->authorizedLocations()->contains(fn ($location) => $user->can('manageLocation', [\App\Models\Purchase::class, $location]) || $user->hasPermissionAt(\App\Enums\Permission::FinanceAccess, $location) || $user->holdsRoleAt(\App\Enums\Role::ProductionManager, $location)))
                    <flux:button size="sm" icon="shopping-cart" :href="route('purchases')" wire:navigate>{{ __('Purchases and expenses') }}</flux:button>
                @endif
                @if ($user->locationsWhere(\App\Enums\Permission::ViewReports)->contains(fn ($location) => $user->holdsRoleAt(\App\Enums\Role::LocationManager, $location)))
                    <flux:button size="sm" icon="chart-bar" :href="route('profitability')" wire:navigate>{{ __('Location profitability') }}</flux:button>
                @endif
            </div>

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
