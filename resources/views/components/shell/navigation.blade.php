@props(['centers', 'externalSurfaces', 'current', 'shell', 'leadsUrl', 'customersUrl', 'jobsUrl'])

@php
    $link = 'flex min-h-11 items-center gap-2.5 rounded-lg px-2.5 text-sm font-semibold hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-wall-teal lg:min-h-10';
    $selected = 'bg-banana/30 shadow-[inset_3px_0_var(--color-banana)] hover:bg-banana/40';
    $heading = 'mb-2 px-2.5 text-xs font-semibold tracking-wider text-zinc-600 uppercase';
    $shortcuts = [
        [$leadsUrl, __('Leads'), 'identification', request()->routeIs('leads', 'leads.show', 'leads.create', 'leads.customer')],
        [$customersUrl, __('Customers'), 'user-group', request()->routeIs('customers', 'customers.*')],
        [$jobsUrl, __('Jobs'), 'briefcase', request()->routeIs('production.workspace')],
        [$current?->id === 'marketing' ? null : $shell->shortcutUrl('sales.calendar'), __('Calendar'), 'calendar-days', request()->routeIs('sales.calendar')],
        [$shell->shortcutUrl('production.schedule'), __('Schedule'), 'truck', request()->routeIs('production.schedule')],
    ];
@endphp

<nav aria-label="{{ __('Main navigation') }}" class="flex flex-col gap-5" data-test="primary-navigation">
    <a href="{{ route('dashboard') }}" title="{{ __('Home') }}" wire:navigate @if (request()->routeIs('dashboard')) aria-current="page" @endif
        @class([$link, $selected => request()->routeIs('dashboard')])>
        <flux:icon.home class="size-4 shrink-0" />
        {{ __('Home') }}
    </a>

    @if (array_filter(array_column($shortcuts, 0)))
        <div class="border-t border-zinc-200 pt-5">
            <p class="{{ $heading }}">{{ __('Shortcuts') }}</p>
            <ul class="space-y-0.5">
                @foreach ($shortcuts as [$url, $label, $icon, $active])
                    @continue(! $url)
                    <li>
                        <a href="{{ $url }}" wire:navigate title="{{ $label }}" @class([$link, $selected => $active])>
                            <flux:icon :name="$icon" class="size-4 shrink-0" />
                            {{ $label }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @foreach ([__('Centers') => $centers, __('External') => $externalSurfaces] as $group => $destinations)
        @if ($destinations !== [])
            <div class="border-t border-zinc-200 pt-5">
                <p class="{{ $heading }}">{{ $group }}</p>
                <ul class="space-y-0.5">
                    @foreach ($destinations as $destination)
                        <li>
                            <a href="{{ route($destination->route) }}" title="{{ $destination->label }}" aria-label="{{ $destination->label }}" wire:navigate
                                @if ($current?->id === $destination->id) aria-current="location" @endif
                                class="{{ $link }} aria-[current=location]:bg-cream">
                                <flux:icon :name="$destination->icon" class="size-4 shrink-0" />
                                {{ Str::beforeLast($destination->label, ' Center') }}
                                @if ($destination->children !== [])
                                    <flux:icon.chevron-right variant="micro" class="ms-auto size-3.5 shrink-0 text-zinc-600 {{ $current?->id === $destination->id ? 'rotate-90' : '' }}" />
                                @endif
                            </a>
                            @if ($current?->id === $destination->id)
                                <x-shell.center-nav :center="$destination" :$shell />
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    @endforeach
</nav>
