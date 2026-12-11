@if ($crewPhotos !== [])
    <section class="crew-section crew-photo-sheet" data-test="work-order-photos">
        <h2>{{ __('Work package photos') }}</h2>
        @foreach (array_chunk($crewPhotos, 2) as $row)
            <div class="crew-photo-row" wire:key="crew-photo-row-{{ $row[0]['id'] }}">
                @foreach ($row as $photo)
                    <figure class="crew-photo" wire:key="crew-photo-{{ $photo['id'] }}" x-data="{ unavailable: false }">
                        @if ($photo['source'] !== null)
                            <img src="{{ $photo['source'] }}" alt="{{ $photo['name'] }}" x-on:error="unavailable = true" x-show="!unavailable">
                            @unless ($pdfCopy ?? false)
                                <p class="crew-photo-unavailable" x-cloak x-show="unavailable">{{ __('Image unavailable. Ask Production for a copy.') }}</p>
                            @endunless
                        @else
                            <p class="crew-photo-unavailable">{{ __('Image unavailable. Ask Production for a copy.') }}</p>
                        @endif
                        <figcaption><b>{{ __($photo['kind']) }}</b> &middot; {{ $photo['name'] }}</figcaption>
                    </figure>
                @endforeach
                @if (count($row) === 1)
                    <div class="crew-photo" aria-hidden="true"></div>
                @endif
            </div>
        @endforeach
    </section>
@endif
