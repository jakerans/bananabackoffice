@inject('shell', \App\Support\Navigation\Shell::class)

@php
    $hasAccess = $shell->centers() !== [] || $shell->externalSurfaces() !== [];
    $context = $shell->locationContext();
    $queueUrl = $shell->shortcutUrl('marketing.call_center.queue');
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
            @if(auth()->user()->authorizedLocations()->contains(fn($location)=> auth()->user()->can('manageLocation',[\App\Models\Purchase::class,$location]) || auth()->user()->hasPermissionAt(\App\Enums\Permission::FinanceAccess,$location) || auth()->user()->holdsRoleAt(\App\Enums\Role::ProductionManager,$location)))
                <div><flux:button size="sm" icon="shopping-cart" :href="route('purchases')" wire:navigate>{{ __('Purchases and expenses') }}</flux:button></div>
            @endif
            @if(auth()->user()->locationsWhere(\App\Enums\Permission::ViewReports)->contains(fn($location) => auth()->user()->holdsRoleAt(\App\Enums\Role::LocationManager, $location)))
                <div><flux:button size="sm" icon="chart-bar" :href="route('profitability')" wire:navigate>{{ __('Location profitability') }}</flux:button></div>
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
            @if ($queueUrl !== null || auth()->user()->canAny([\App\Enums\Permission::SalesAccess, \App\Enums\Permission::ProductionAccess, \App\Enums\Permission::FinanceAccess]))
                <livewire:pages::attention.daily-work />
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
