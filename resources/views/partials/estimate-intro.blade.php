@use('App\Enums\EstimateType')

<div class="homeowner-intro" data-test="recipient-details">
    <div class="min-w-0">
        @if ($estimate->recipientName())
            <p class="homeowner-label">{{ __('Prepared for :name', ['name' => $estimate->recipientName()]) }}</p>
        @endif
        <h1 class="homeowner-title">
            {{ match ($estimate->estimate_type) {
                EstimateType::ResidentialInterior => __('Your interior repaint'),
                EstimateType::ResidentialExterior => __('Your exterior repaint'),
                default => __('Your painting estimate'),
            } }}
        </h1>
        @if ($property)
            <p class="text-zinc-600">{{ $property }}</p>
        @endif
        <p class="mt-3 flex items-start gap-2 text-sm" data-test="prepared-by">
            <flux:icon.user class="mt-0.5 size-4 shrink-0" />
            <span>
                @if (filled($estimate->created_by_name))
                    {{ __('Prepared by :name', ['name' => $estimate->created_by_name]) }} ·
                @endif
                {{ __('Banana Painting') }} {{ $estimate->location->name }}
            </span>
        </p>
        @if (isset($delivery))
            <p class="mt-1 text-sm text-zinc-600">{{ __('Link expires :date', ['date' => $delivery->expiresAt()->timezone(config('app.display_timezone'))->format('M j, Y')]) }}</p>
        @endif
    </div>
    @if ($estimate->estimate_type === EstimateType::ResidentialInterior)
        <img src="{{ asset('images/estimate-living-room.svg') }}" width="408" height="216" alt="" class="print:hidden">
    @endif
</div>
