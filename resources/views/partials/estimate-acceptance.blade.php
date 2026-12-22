@use('App\Support\Money')
@use('App\Support\Pricing\EstimateText')

@php
    $added = array_sum(array_column($choices['added'], 'cents'));
    $options = collect([...$choices['optional'], ...$choices['added']])->keyBy('key');
@endphp

<div wire:key="review-options" class="accept-options relative grid md:grid-cols-[7fr_5fr]" data-test="review-options">
    <button type="button" class="absolute end-3 top-3 grid size-8 place-items-center rounded text-slate-500 hover:bg-slate-100"
            wire:click="backToEstimate" wire:loading.attr="disabled" x-ref="cancelReview" autofocus aria-label="{{ __('Close') }}" data-test="cancel-review">
        <flux:icon.x-mark class="size-4" />
    </button>

    <section class="min-w-0 px-6 pt-4 pb-6">
        <h2 class="pe-6 text-lg font-medium">{{ __('Want to add anything else?') }}</h2>
        <p class="mt-1 text-slate-500">{{ __('Select from any of the options below.') }}</p>
        <ul class="mt-4 grid gap-3">
            @foreach ([...$this->rows['optional'], ...$this->rows['added']] as $original)
                @php
                    $row = $options->get($original['key']);
                    $chosen = in_array($row['key'], $reviewSelection, true);
                    $amount = '+'.Money::format($row['cents'], showCents: true);
                @endphp
                <li wire:key="review-{{ $row['key'] }}" @class(['min-h-[94px] rounded-xl border border-(--quote-border) py-2 ps-4 pe-2', 'bg-(--quote-backdrop)' => $chosen])>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 font-medium">
                        <h3 class="me-auto">{{ $row['title'] }}</h3>
                        <span>{{ $amount }}</span>
                        <span class="h-3.5 border-s border-slate-200" aria-hidden="true"></span>
                        <button type="button" data-test="review-extra"
                            aria-label="{{ $chosen ? __('Remove :name', ['name' => $row['title']]) : __('Add :name, :amount', ['name' => $row['title'], 'amount' => $amount]) }}"
                            aria-pressed="{{ $chosen ? 'true' : 'false' }}"
                            title="{{ $chosen ? __('Remove option') : __('Add option') }}"
                            class="inline-flex min-h-9 items-center gap-1 rounded bg-(--quote-pale) px-2.5 text-[13px] text-slate-600 hover:bg-slate-200 disabled:opacity-60 aria-pressed:bg-(--quote-blue) aria-pressed:text-white sm:min-h-8"
                            wire:click="chooseReviewExtra('{{ $row['key'] }}', {{ $chosen ? 'false' : 'true' }})" wire:loading.attr="disabled">
                            @if ($chosen)
                                <flux:icon.check variant="micro" /> {{ __('Added') }}
                            @else
                                <flux:icon.plus variant="micro" /> {{ __('Add') }}
                            @endif
                        </button>
                    </div>
                    @if ($row['description'])
                        <div class="estimate-prose mt-1 whitespace-pre-line text-slate-500">{{ EstimateText::html($row['description']) }}</div>
                    @endif
                </li>
            @endforeach
        </ul>
    </section>

    <section class="min-w-0 border-(--quote-border) px-4 pt-4 pb-6 max-md:border-t md:border-s">
        <h2 class="ms-2 mb-4 text-xl font-semibold">{{ __('Breakdown') }}</h2>
        <div class="mx-4 grid gap-3.5">
            <p class="flex justify-between gap-3">{{ __('Subtotal') }} <span>{{ Money::format($price->subtotalCents - $added, showCents: true) }}</span></p>
            @if ($choices['added'] !== [])
                <div x-data="{ expanded: false }" wire:key="added-breakdown">
                    <div class="flex justify-between gap-3">
                        <button type="button" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded" data-test="review-breakdown"
                                class="group inline-flex items-center gap-1 text-slate-500 hover:underline">
                            {{ __('Options Added') }} <flux:icon.chevron-down variant="micro" class="group-aria-expanded:rotate-180" />
                        </button>
                        <span>+{{ Money::format($added, showCents: true) }}</span>
                    </div>
                    <ul x-cloak x-show="expanded" class="mt-3 grid gap-2 border-s border-slate-200 ps-3.5" data-test="review-added">
                        @foreach ($choices['added'] as $row)
                            <li class="flex justify-between gap-3"><span class="text-slate-500">{{ $row['title'] }}</span> +{{ Money::format($row['cents'], showCents: true) }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @foreach ($price->discounts as $discount)
                @if ($discount['cents'] > 0)
                    <p class="flex justify-between gap-3 text-teal-700">{{ $discount['discount']->name }} <span>&minus;{{ Money::format($discount['cents'], showCents: true) }}</span></p>
                @endif
            @endforeach
            @if ($price->taxCents > 0)
                <p class="flex justify-between gap-3">{{ __('Tax') }} <span>{{ Money::format($price->taxCents, showCents: true) }}</span></p>
            @endif
        </div>
        <p class="mt-5 mb-4 flex min-h-[52px] items-center justify-between gap-3 rounded-xl bg-(--quote-pale) px-4 text-[13px] font-medium" role="status" aria-atomic="true">
            {{ __('Total') }} <span class="text-lg font-semibold" data-test="review-total">{{ Money::format($price->totalCents, showCents: true) }}</span>
        </p>
        @if ($this->canAccept)
            <button type="button" wire:click="continueToSignature" wire:loading.attr="disabled" data-test="accept-sign"
                    class="min-h-10 w-full rounded-xl border border-amber-400 bg-[#ffdc00] font-medium text-black hover:bg-yellow-300 disabled:opacity-60">
                {{ __('Accept & Sign') }}
            </button>
        @else
            <p role="alert">{{ __('Please contact your estimator to confirm the final price.') }}</p>
        @endif
    </section>
</div>
