@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')

<div class="flex flex-col gap-2 pt-3" data-test="option-total">
    <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-sm">
        <dt class="text-zinc-500">{{ __('Hours') }}</dt><dd class="text-end tabular-nums">{{ $priced->hours }}@if ($priced->prepHours > 0) + {{ $priced->prepHours }} {{ __('prep') }}@endif</dd>
        <dt class="text-zinc-500">{{ __('Labor') }}</dt><dd class="text-end tabular-nums">{{ Money::format($priced->workCents) }}</dd>
        <dt class="text-zinc-500">{{ __('Paint') }}</dt><dd class="text-end tabular-nums">{{ Money::format($priced->materialsCents) }}</dd>
        <dt class="text-zinc-500">{{ __('Line items') }}</dt><dd class="text-end tabular-nums">{{ Money::format($priced->lineItemsCents) }}</dd>
        <dt class="text-zinc-500">{{ __('Subtotal') }}</dt><dd class="text-end tabular-nums">{{ Money::format($priced->subtotalCents) }}</dd>
        @foreach ($priced->discounts as $given)
            <dt class="text-zinc-500">{{ $given['discount']->name }}</dt><dd class="text-end tabular-nums">−{{ Money::format($given['cents']) }}</dd>
        @endforeach
        @if ($estimate->tax_name)
            <dt class="text-zinc-500">{{ $estimate->tax_name }} ({{ Decimal::plain($estimate->tax_percent) }}%)</dt><dd class="text-end tabular-nums">{{ Money::format($priced->taxCents) }}</dd>
        @endif
        <dt class="font-medium text-ink">{{ __('Total') }}</dt><dd class="text-end text-lg font-semibold tabular-nums text-ink" data-test="option-total-amount">{{ Money::format($priced->totalCents) }}</dd>
    </dl>
</div>
