@use('App\Models\EstimateArea')
@use('App\Models\EstimateLineItem')
@use('App\Models\EstimateSurface')
@use('App\Support\Money')

@php
    $extras = collect($sections['optional'])->collapse()->reject(fn ($row) => $row['excluded']
        || ($row['part'] instanceof EstimateLineItem && $row['part']->hidden_on_work_order));
@endphp
<section class="border-t border-slate-200 px-4 pt-7 pb-5 text-sm wrap-anywhere lg:px-5 print:hidden"
         x-data="{ visible: true }" data-test="work-order-options" aria-label="{{ __('Estimate options') }}">
    <div class="quote-box bg-(--quote-backdrop)!">
        <header class="flex items-center justify-between gap-2">
            <h3>{{ __('Options') }}</h3>
            <button type="button" class="inline-flex shrink-0 items-center gap-1 text-slate-600 hover:text-blue-700"
                    x-on:click="visible = !visible" x-bind:aria-expanded="visible" aria-controls="work-order-option-rows" data-test="toggle-options">
                <flux:icon.eye-slash variant="micro" x-show="visible" />
                <flux:icon.eye variant="micro" x-show="!visible" x-cloak />
                <span x-text="visible ? @js(__('Hide')) : @js(__('Show'))">{{ __('Hide') }}</span>
            </button>
        </header>
        <div id="work-order-option-rows" x-show="visible" class="divide-y divide-slate-200">
            @foreach ($extras as $row)
                @php
                    $part = $row['part'];
                    $room = $row['area'];
                    $openRoom = $part instanceof EstimateSurface;
                    $edit = match (true) {
                        $openRoom => 'editArea('.$room->id.', '.$part->id.')',
                        $part instanceof EstimateArea => 'editArea('.$part->id.')',
                        default => 'editLineItem('.$part->id.')',
                    };
                    $summary = collect($row['surfaces'])->map(fn ($surface) => $surface['part']->rateSnapshot()->customerName())->implode(' · ');
                @endphp
                <div class="flex items-start gap-2 px-4 py-3" wire:key="order-option-{{ $part->scopeKey() }}">
                    <button type="button" wire:click="{{ $edit }}" class="min-w-0 flex-1 py-1 text-start text-[15px] font-medium hover:text-blue-700">
                        {{ $row['name'] }}
                        @if ($summary)
                            <span class="block font-normal text-slate-600">{{ $summary }}</span>
                        @endif
                    </button>
                    <span class="py-1 text-end text-[15px] font-medium tabular-nums">{{ Money::format($row['cents'], showCents: true) }}</span>
                    @include('partials.estimate-item-menu', ['target' => $part])
                </div>
            @endforeach
        </div>
    </div>
    <button type="button" wire:click="chooseItem(true)" x-show="visible" class="quote-add" data-test="add-option">
        <flux:icon.plus variant="mini" />{{ __('Add Option') }}
    </button>
</section>
