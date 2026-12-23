@use('App\Models\EstimateArea')
@use('App\Models\EstimateLineItem')
@use('App\Models\EstimateSurface')
@use('App\Support\Money')
@use('App\Support\Projects\EstimateWorkOrder')

@php
    $extras = collect($sections['optional'])->collapse()->reject(fn ($row) => $row['excluded']
        || ($row['part'] instanceof EstimateLineItem && $row['part']->hidden_on_work_order));
    $lineHours = $this->option->lineItems->mapWithKeys(fn ($item, $index) => [$item->id => $priced->lineItems[$index]->hours]);
    $optionViews = ['price' => __('Customer/Price'), 'hours' => __('Crew/Hours')];
@endphp
@if ($editable || $extras->isNotEmpty())
<section class="border-t border-slate-200 px-4 py-5 text-sm wrap-anywhere lg:px-5 print:hidden"
         x-data="{ visible: true, optionView: 'price' }" data-test="work-order-options" aria-label="{{ __('Estimate options') }}">
    <div class="mb-1.5 flex justify-end">
        <flux:dropdown position="bottom" align="end">
            <button type="button" class="group inline-flex items-center gap-2 rounded-md px-1.5 py-2 text-[13px] font-medium text-(--quote-muted) hover:bg-slate-100" data-test="crew-option-view">
                <flux:icon.eye variant="outline" class="size-3.5" />
                <span x-text="(@js($optionViews))[optionView]">{{ $optionViews['price'] }}</span>
                <flux:icon.chevron-down variant="micro" class="size-3 group-aria-expanded:rotate-180" />
            </button>
            <flux:menu class="estimate-action-menu min-w-[180px]! rounded-xl! border-(--quote-border)! p-1.5! shadow-none!">
                @foreach ($optionViews as $mode => $label)
                    <flux:menu.item x-on:click="optionView = '{{ $mode }}'" x-bind:class="optionView === '{{ $mode }}' && 'bg-(--quote-pale)'"
                        data-test="crew-option-{{ $mode }}">{{ $label }}</flux:menu.item>
                @endforeach
            </flux:menu>
        </flux:dropdown>
    </div>
    <div class="quote-box">
        <header class="flex items-center justify-between gap-2">
            <h3>{{ __('Options') }}</h3>
            <button type="button" class="inline-flex shrink-0 items-center gap-1 text-[13px] font-medium text-(--quote-muted) hover:text-blue-700"
                    x-on:click="visible = !visible" x-bind:aria-expanded="visible" aria-controls="work-order-option-rows" data-test="toggle-options">
                <flux:icon.eye-slash variant="outline" class="size-4" x-show="visible" />
                <flux:icon.eye variant="outline" class="size-4" x-show="!visible" x-cloak />
                <span x-text="visible ? @js(__('Hide')) : @js(__('Show'))">{{ __('Hide') }}</span>
            </button>
        </header>
        @unless ($editable)
            <p class="border-b border-slate-200 px-4 py-2 text-sm text-slate-600">{{ __('These options are excluded from the work order and its hours.') }}</p>
        @endunless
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
                    $surfaces = collect($row['surfaces']);
                    $summary = $surfaces->map(fn ($surface) => $surface['part']->rateSnapshot()->customerName())->implode(' · ');
                    $crewSummary = $surfaces->map(fn ($surface) => $surface['part']->rateSnapshot()->name)->implode(' · ');
                    $hours = $part instanceof EstimateLineItem
                        ? $lineHours[$part->id]
                        : $surfaces->sum(fn ($surface) => $surface['price']->hours + $surface['price']->prepHours);
                @endphp
                <div class="flex items-start gap-4 px-4 py-3" wire:key="order-option-{{ $part->scopeKey() }}">
                    <button type="button" @if ($editable) wire:click="{{ $edit }}" @else disabled @endif
                        class="min-w-0 flex-1 py-1 text-start text-[15px] leading-5 enabled:hover:text-blue-700 disabled:cursor-default">
                        {{ $row['name'] }}
                        @if ($summary)
                            <span x-show="optionView === 'price'" class="block">{{ $summary }}</span>
                            <span x-show="optionView === 'hours'" x-cloak class="block">{{ $crewSummary }}</span>
                        @endif
                    </button>
                    <span class="py-1 text-end text-[15px] font-medium tabular-nums">
                        <span x-show="optionView === 'price'">{{ Money::format($row['cents'], showCents: true) }}</span>
                        <span x-show="optionView === 'hours'" x-cloak data-test="crew-option-duration">{{ __(':hours hr', ['hours' => EstimateWorkOrder::quantity($hours)]) }}</span>
                    </span>
                    @if ($editable)
                        @include('partials.estimate-item-menu', ['target' => $part])
                    @endif
                </div>
            @endforeach
        </div>
    </div>
    @if ($editable)
        <button type="button" wire:click="chooseItem(true)" x-show="visible" class="quote-add" data-test="add-option">
            <flux:icon.plus variant="mini" />{{ __('Add Option') }}
        </button>
    @endif
</section>
@endif
