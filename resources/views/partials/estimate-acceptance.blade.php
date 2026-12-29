@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')

@php
    $added = array_sum(array_column($choices['added'], 'cents'));
    $options = collect([...$choices['optional'], ...$choices['added']])->keyBy('key');
@endphp

<div wire:key="review-options" class="accept-options relative grid lg:grid-cols-[7fr_5fr] lg:grid-rows-[auto_1fr]" data-test="review-options"
     x-bind:class="{ 'show-breakdown': breakdown }">
    <button type="button" x-ref="reviewClose" class="absolute end-3 top-3 z-10 grid size-8 place-items-center rounded bg-white text-zinc-600 hover:bg-zinc-100"
            wire:click="backToEstimate" wire:loading.attr="disabled" x-init="$nextTick(() => $el.focus())" autofocus aria-label="{{ __('Close') }}" data-test="cancel-review">
        <flux:icon.x-mark class="size-5 sm:size-4" />
    </button>

    <section class="accept-selection min-w-0 px-4 pt-4 pb-5 sm:px-6 lg:row-span-2 lg:pb-6">
        <p class="homeowner-label mb-2">{{ __('Review your estimate') }}</p>
        <h2 class="pe-6 text-lg font-medium">{{ __('Want to add anything else?') }}</h2>
        <p class="mt-1 text-zinc-600">{{ $this->details['property'] ?: __('Select from any of the options below.') }}</p>
        <ul class="mt-4 grid gap-3 max-lg:mt-5">
            @foreach ([...$this->rows['optional'], ...$this->rows['added']] as $original)
                @php
                    $row = $options->get($original['key']);
                    $chosen = in_array($row['key'], $reviewSelection, true);
                    $amount = '+'.Money::format($row['cents'], showCents: true);
                @endphp
                <li wire:key="review-{{ $row['key'] }}" class="min-h-[94px] rounded-xl border border-(--quote-border) bg-white py-2 ps-4 pe-2">
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 font-medium">
                        <h3 class="me-auto">{{ $row['title'] }}</h3>
                        <span class="tabular-nums">{{ $amount }}</span>
                        <span class="h-3.5 border-s border-zinc-200" aria-hidden="true"></span>
                        <button type="button" data-test="review-extra"
                            aria-label="{{ $chosen ? __('Remove :name', ['name' => $row['title']]) : __('Add :name, :amount', ['name' => $row['title'], 'amount' => $amount]) }}"
                            aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                            title="{{ $chosen ? __('Remove option') : __('Add option') }}"
                            class="relative inline-flex min-h-7 min-w-16 items-center justify-center gap-1 rounded-md bg-(--quote-pale) px-2.5 text-[13px] text-zinc-600 before:absolute before:inset-x-0 before:-inset-y-2 hover:bg-zinc-200 disabled:opacity-60 aria-pressed:bg-(--quote-blue) aria-pressed:text-white"
                            wire:click="chooseReviewExtra('{{ $row['key'] }}', {{ $chosen ? 'false' : 'true' }})" wire:loading.attr="disabled">
                            @if ($chosen)
                                <flux:icon.check variant="micro" /> {{ __('Added') }}
                            @else
                                <flux:icon.plus variant="micro" /> {{ __('Add') }}
                            @endif
                        </button>
                    </div>
                    @if ($row['description'])
                        <div class="estimate-prose mt-1 whitespace-pre-line text-zinc-600">{{ EstimateText::html($row['description']) }}</div>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>

    <section class="accept-breakdown min-w-0 border-(--quote-border) px-4 pt-4 sm:max-lg:border-t sm:max-lg:pb-5 lg:border-s">
        <h2 class="mb-4 text-xl font-semibold sm:ms-2">{{ __('Breakdown') }}</h2>
        @if ($this->details['property'])
            <p class="mb-4 text-sm text-zinc-600 sm:hidden">{{ $this->details['property'] }}</p>
        @endif
        <div class="grid gap-3.5 tabular-nums sm:mx-4">
            <p class="flex justify-between gap-3">{{ __('Subtotal') }} <span>{{ Money::format($price->subtotalCents - $added, showCents: true) }}</span></p>
            @if ($choices['added'] !== [])
                <div wire:key="added-breakdown">
                    <div class="flex justify-between gap-3">
                        <button type="button" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded" aria-controls="added-option-details" data-test="review-breakdown"
                                class="group relative inline-flex items-center gap-1 text-zinc-600 before:absolute before:inset-x-0 before:-inset-y-2 hover:underline">
                            {{ __('Options Added') }} <flux:icon.chevron-down variant="micro" class="group-aria-expanded:rotate-180" />
                        </button>
                        <span>+{{ Money::format($added, showCents: true) }}</span>
                    </div>
                    <ul id="added-option-details" x-cloak x-show="expanded" class="mt-3 grid gap-2 border-s border-zinc-200 py-1 ps-3.5" data-test="review-added">
                        @foreach ($choices['added'] as $row)
                            <li wire:key="review-added-{{ $row['key'] }}" class="flex justify-between gap-3"><span class="text-zinc-600">{{ $row['title'] }}</span> +{{ Money::format($row['cents'], showCents: true) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @foreach ($price->discounts as $discount)
                @if ($discount['cents'] > 0)
                    <p class="flex justify-between gap-3 text-wall-teal">{{ $discount['discount']->name }} <span>&minus;{{ Money::format($discount['cents'], showCents: true) }}</span></p>
                @endif
            @endforeach
            @if ($price->taxCents > 0)
                <p class="flex justify-between gap-3">{{ __('Tax') }} <span>{{ Money::format($price->taxCents, showCents: true) }}</span></p>
            @endif
            <p class="homeowner-deposit text-sm">{{ \App\Support\Agreements\AgreementDetails::depositLine($this->details) }}</p>
        </div>
    </section>
    <footer class="accept-actions min-w-0 border-(--quote-border) sm:max-lg:flex sm:max-lg:items-center sm:max-lg:justify-between sm:max-lg:gap-4 sm:max-lg:border-t sm:max-lg:px-4 sm:max-lg:py-3 lg:border-s lg:px-4 lg:pt-5 lg:pb-6">
        <p class="accept-total flex sm:max-lg:flex-col sm:max-lg:text-xs sm:max-lg:text-zinc-600 lg:mb-4 lg:min-h-[52px] lg:items-center lg:justify-between lg:gap-3 lg:rounded-xl lg:px-4 lg:text-[13px] lg:font-medium" role="status" aria-atomic="true">
            {{ __('Total') }} <span class="text-lg font-semibold text-(--quote-ink) tabular-nums sm:max-lg:leading-6" data-test="review-total">{{ Money::format($price->totalCents, showCents: true) }}</span>
        </p>
        <div class="accept-buttons">
            <button type="button" data-test="phone-review" wire:loading.attr="disabled"
                    x-on:click="breakdown = true; $nextTick(() => $refs.reviewClose.focus())"
                    class="ms-auto inline-flex min-h-11 items-center gap-2 rounded-xl border border-banana bg-banana font-nav px-5 font-semibold text-ink hover:bg-banana/85 disabled:opacity-60 sm:hidden">
                {{ __('Review') }} <flux:icon.chevron-right variant="micro" />
            </button>
            <button type="button" data-test="phone-back" aria-label="{{ __('Back') }}"
                    x-on:click="breakdown = false; $nextTick(() => $refs.reviewClose.focus())"
                    class="grid size-11 shrink-0 place-items-center rounded-xl border border-(--quote-border) hover:bg-zinc-50 sm:hidden">
                <flux:icon.chevron-left variant="mini" />
            </button>
            @if ($this->canAccept)
                <button type="button" wire:click="continueToSignature" x-on:click="breakdown = true" wire:loading.attr="disabled" data-test="accept-sign"
                        class="min-h-11 rounded-xl border border-banana bg-banana font-nav px-5 font-semibold text-ink hover:bg-banana/85 disabled:opacity-60 lg:min-h-10 lg:w-full">
                    {{ __('Accept & Sign') }}
                </button>
            @else
                <p role="alert">{{ __('Please contact your estimator to confirm the final price.') }}</p>
            @endif
        </div>
    </footer>
</div>
