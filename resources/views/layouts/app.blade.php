@inject('shell', \App\Support\Navigation\Shell::class)

@php
    $editor = request()->routeIs('leads.estimate');
    $estimating = $editor || request()->routeIs('estimates.index');
    $directory = $estimating ? $shell->estimateDirectoryUrl() : null;
    $currentDestination = $shell->currentDestination();
    $leadsUrl = $shell->shortcutUrl('shared.leads');
    $customersUrl = $shell->shortcutUrl('shared.customers');
    $jobsUrl = $shell->shortcutUrl('production.workspace');
    $centers = $shell->centers();
    $externalSurfaces = $shell->externalSurfaces();
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body @class(['min-h-screen bg-cream text-ink antialiased', 'estimate-shell' => $estimating]) x-data="{ compact: false }"
        @if ($estimating)
            x-init="(() => { try { compact = sessionStorage.getItem('estimate-compact') === 'true' } catch {} })()"
        @endif x-bind:class="{ 'nav-compact': compact }">
        <a href="#main-content" class="sr-only z-60 rounded-md bg-card px-4 py-3 font-bold text-ink focus:not-sr-only focus:fixed focus:start-2 focus:top-2">{{ __('Skip to content') }}</a>
        @include('partials.impersonation-banner')

        <header class="dark bg-ink text-white print:hidden" data-app-header>
            <div @class(['flex items-stretch', 'h-14' => $estimating, 'h-16' => ! $estimating])>
                <x-app-logo :href="route('dashboard')" wire:navigate class="justify-center border-e border-b border-zinc-200 bg-card px-2 sm:px-4 lg:w-44" height="h-6 sm:h-9 lg:h-11" />

                <div class="flex min-w-0 flex-1 items-center gap-1 px-2 sm:gap-2 sm:px-3 lg:gap-3 lg:px-5">
                    <flux:button variant="ghost" icon="bars-3" class="shrink-0 max-[23rem]:size-10! max-[23rem]:gap-0! max-[23rem]:px-0! lg:hidden!" x-on:click="$refs.mobileNav.showModal()" aria-haspopup="dialog" aria-controls="mobile-navigation">
                        <span class="max-[23rem]:sr-only">{{ __('Menu') }}</span>
                    </flux:button>
                    <div class="min-w-0 flex-1">
                        <x-shell.search :$leadsUrl :$customersUrl class="hidden max-w-96 lg:flex" />
                    </div>
                    <x-shell.location-switcher :shell="$shell" />
                    <x-shell.attention-link />
                    <livewire:pages::notifications.bell />
                    <x-desktop-user-menu />
                </div>
            </div>
        </header>

        <dialog id="mobile-navigation" x-ref="mobileNav" aria-labelledby="mobile-navigation-title"
            x-on:click.self="$el.close()" x-on:livewire:navigating.window="if ($el.open) $el.close()"
            x-on:resize.window="if ($el.open && window.matchMedia('(min-width: 64rem)').matches) $el.close()"
            class="fixed inset-y-0 start-0 end-auto m-0 h-dvh max-h-dvh w-72 max-w-[92vw] overflow-y-auto overscroll-contain border-0 bg-card p-0 text-ink shadow-xl backdrop:bg-ink/40 print:hidden">
            <div class="min-h-full p-4">
                <div class="mb-4 flex items-center justify-between border-b border-zinc-200 pb-3">
                    <span id="mobile-navigation-title" class="font-nav font-bold">{{ __('Menu') }}</span>
                    <flux:button variant="ghost" icon="x-mark" autofocus aria-label="{{ __('Close menu') }}" x-on:click="$refs.mobileNav.close()" />
                </div>
                <x-shell.search :$leadsUrl :$customersUrl class="mb-4 flex" />
                <x-shell.navigation :$jobsUrl :$leadsUrl :$customersUrl :$centers :$externalSurfaces :current="$currentDestination" :$shell />
            </div>
        </dialog>

        <livewire:pages::sales.close-out-prompt />
        @if (request()->routeIs('dashboard'))
            <livewire:pages::sales.handoff-prompt />
        @endif

        <div class="min-h-[calc(100dvh-4rem)] lg:grid lg:grid-cols-[11rem_minmax(0,1fr)] print:block">
            <aside class="hidden border-e border-zinc-200 bg-card lg:block print:hidden!">
                <div class="sticky top-0 max-h-dvh overflow-y-auto overscroll-contain px-2.5 py-5" id="desktop-navigation">
                    <x-shell.navigation :$jobsUrl :$leadsUrl :$customersUrl :$centers :$externalSurfaces :current="$currentDestination" :$shell />
                    @if ($estimating)
                        <button type="button" class="mt-4 inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-md border border-zinc-300 text-sm font-medium hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-wall-teal" data-test="toggle-navigation"
                            x-on:click="(() => { compact = !compact; try { sessionStorage.setItem('estimate-compact', String(compact)) } catch {} })()"
                            x-bind:aria-expanded="!compact" aria-label="{{ __('Toggle navigation') }}" title="{{ __('Toggle navigation') }}">
                            <flux:icon.chevron-left variant="mini" x-bind:class="compact && 'rotate-180'" />
                            <span x-show="!compact">{{ __('Collapse menu') }}</span>
                        </button>
                    @endif
                </div>
            </aside>
            <main id="main-content" tabindex="-1" data-table-scroll-label="{{ __('Scrollable table. Use the left and right arrow keys to see more columns.') }}" @class(['min-w-0 outline-none print:p-0', 'relative' => $editor, 'px-4 py-5 sm:px-6 lg:px-8 lg:py-6' => ! $editor])>
                @if ($editor)
                    <div class="quote-trail">
                        @if ($directory)
                            @php
                                $parent = \Illuminate\Support\Arr::last($shell->pageParents($currentDestination));
                                $inquiry = request()->route('lead')->displayName() ?? $parent['label'];
                                $back = $shell->estimateReturnLink($directory, $parent);
                            @endphp
                            <nav aria-label="{{ __('Breadcrumb') }}" class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-sm text-wall-teal" data-test="page-orientation">
                                <a href="{{ $back['url'] }}" data-test="estimate-return" @if (! str_contains($back['url'], '#')) wire:navigate @endif
                                    class="inline-flex min-h-8 items-center gap-1 font-semibold underline-offset-4 hover:underline">
                                    <flux:icon.arrow-left variant="mini" />{{ $back['label'] }}
                                </a>
                                <div class="flex min-w-0 flex-1 items-center gap-2 max-sm:basis-full">
                                    @if (request('from') !== 'estimates')
                                        <a href="{{ $directory }}" wire:navigate title="{{ __('Sales Center') }} · {{ __('Estimates') }}" class="font-medium hover:underline">{{ __('Estimates') }}</a>
                                    @endif
                                    <span class="shrink-0 font-semibold tabular-nums text-ink">#{{ request()->route('estimate')->id }}</span>
                                    <span aria-hidden="true" class="text-zinc-400">/</span>
                                    <a href="{{ $parent['url'] }}" wire:navigate class="truncate font-semibold hover:underline"
                                        data-test="estimate-breadcrumb" data-inquiry="{{ $inquiry }}"
                                        title="{{ __('Open original inquiry for :name', ['name' => $inquiry]) }}{{ $parent['label'] === $inquiry ? '' : ' · '.$parent['label'] }}"
                                        x-on:estimate-recipient-changed.window="$el.textContent = $event.detail.name || $el.dataset.inquiry">{{ request()->route('estimate')->recipient_name ?? $inquiry }}</a>
                                </div>
                                <span class="sr-only" aria-current="page">{{ $title ?? __('Estimate') }}</span>
                            </nav>
                        @else
                            <x-shell.orientation :shell="$shell" :destination="$currentDestination" :page-title="(string) ($title ?? '')" />
                        @endif
                    </div>
                @else
                    <x-shell.orientation :shell="$shell" :destination="$currentDestination" :page-title="(string) ($title ?? '')" />
                @endif
                {{ $slot }}
            </main>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
