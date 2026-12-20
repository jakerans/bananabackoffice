@props([
    'shell',
])

@php
    $context = $shell->locationContext();
@endphp

@if ($context !== null)
    @if ($shell->canSwitchLocation())
        <flux:dropdown position="bottom" align="end" class="min-w-0 max-sm:shrink-0">
            {{-- On a phone only the pin shows, so the top bar fits the screen; the name stays for screen readers. --}}
            <flux:button variant="ghost" size="sm" icon="map-pin" icon:trailing="chevron-down"
                class="max-w-full max-sm:size-10! max-sm:gap-0! max-sm:px-0! max-sm:[&>svg:last-child]:hidden [&>span]:min-w-0"
                :aria-label="__('Switch location, currently :location', ['location' => $context->label()])"
                :title="$context->label()" data-test="location-switcher">
                <span class="block max-w-64 truncate max-sm:sr-only">{{ $context->label() }}</span>
            </flux:button>

            {{-- Only locations the staff member is authorized for are listed, and the server re-checks the choice. --}}
            <flux:menu class="max-h-[70dvh] max-w-[calc(100vw-1rem)] overflow-y-auto overscroll-contain">
                @foreach ($shell->locationOptions() as $location)
                    <form method="POST" action="{{ route('location.switch') }}" class="w-full" wire:key="location-{{ $location->id }}">
                        @csrf
                        <input type="hidden" name="location" value="{{ $location->id }}" />

                        <flux:menu.item
                            as="button"
                            type="submit"
                            class="min-h-10 w-full cursor-pointer whitespace-normal wrap-anywhere"
                            :icon="$context->is($location) ? 'check' : 'map-pin'"
                            :aria-current="$context->is($location) ? 'true' : null"
                        >
                            {{ $location->name }}
                        </flux:menu.item>
                    </form>
                @endforeach

                @if ($shell->canViewAllLocations())
                    <flux:menu.separator />

                    <form method="POST" action="{{ route('location.switch') }}" class="w-full">
                        @csrf
                        <input type="hidden" name="location" value="{{ \App\Support\Access\CurrentLocation::ALL_LOCATIONS }}" />

                        <flux:menu.item
                            as="button"
                            type="submit"
                            class="w-full cursor-pointer"
                            :icon="$context->isAllLocations ? 'check' : 'globe-americas'"
                            :aria-current="$context->isAllLocations ? 'true' : null"
                        >
                            {{ __('All Locations') }}
                        </flux:menu.item>
                    </form>
                @endif
            </flux:menu>
        </flux:dropdown>
    @else
        <span class="flex min-w-0 items-center gap-1.5 px-2 font-nav text-sm font-medium text-white/80" title="{{ $context->label() }}" data-test="location-label">
            <flux:icon.map-pin variant="micro" class="shrink-0" />
            <span class="max-w-64 truncate max-sm:sr-only">{{ $context->label() }}</span>
        </span>
    @endif
@endif
