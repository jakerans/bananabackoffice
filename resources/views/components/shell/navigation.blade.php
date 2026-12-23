@props(['centers', 'externalSurfaces', 'current', 'shell'])

<nav aria-label="{{ __('Main navigation') }}" class="flex flex-col gap-5" data-test="primary-navigation">
    <a href="{{ route('dashboard') }}" title="{{ __('Home') }}" wire:navigate @if (request()->routeIs('dashboard')) aria-current="page" @endif
        class="flex min-h-11 items-center gap-3 rounded-md px-3 font-nav text-sm font-semibold hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-wall-teal aria-[current=page]:bg-banana/25 aria-[current=page]:font-bold">
        <flux:icon.home variant="mini" class="size-5 shrink-0" />
        {{ __('Home') }}
    </a>

    @foreach ([__('Centers') => $centers, __('External') => $externalSurfaces] as $group => $destinations)
        @if ($destinations !== [])
            <div>
                <p class="mb-1 px-3 font-nav text-xs font-semibold tracking-wide text-zinc-600 uppercase">{{ $group }}</p>
                <ul class="space-y-0.5">
                    @foreach ($destinations as $destination)
                        <li>
                            <a href="{{ route($destination->route) }}" title="{{ $destination->label }}" wire:navigate
                                @if ($current?->id === $destination->id) aria-current="location" @endif
                                class="flex min-h-11 items-center gap-3 rounded-md px-3 font-nav text-sm font-semibold hover:bg-zinc-100 focus-visible:outline-2 focus-visible:outline-wall-teal aria-[current=location]:bg-banana/25 aria-[current=location]:font-bold">
                                <flux:icon :name="$destination->icon" variant="mini" class="size-5 shrink-0" />
                                {{ $destination->label }}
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
