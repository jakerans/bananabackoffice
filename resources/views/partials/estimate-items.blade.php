@use('App\Models\EstimateArea')
@use('App\Models\EstimateLineItem')
@use('App\Models\EstimateSurface')
@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')

@foreach ($sections[$section] as $group => $entries)
    @if ($bySubstrate && $group !== '')
        <h4 class="border-b border-slate-200 bg-slate-50 px-4 py-2 text-xs font-semibold text-slate-600">{{ $group }}</h4>
    @endif
    @foreach ($entries as $row)
        @php
            $part = $row['part'];
            $room = $row['area'];
            $kind = $part instanceof EstimateArea ? 'area' : ($part instanceof EstimateLineItem ? 'line-item' : 'surface');
            $summary = collect($row['surfaces'])->map(fn ($value) => $value['part']->rateSnapshot()->customerName())->implode(' · ');
        @endphp
        <div class="border-b border-slate-200 last:border-b-0" wire:key="work-{{ $section }}-{{ (int) $bySubstrate }}-{{ $part->scopeKey() }}" x-data="{ expanded: false }" data-test="{{ $kind }}-{{ $part->id }}">
            <div class="flex items-start gap-2 px-3 py-4 sm:gap-3 sm:px-4">
                @if ($editable && $section !== 'archived')
                    <input type="checkbox" class="mt-2 size-4 shrink-0 rounded border-slate-300 accent-slate-800" wire:model="selectedWork" value="{{ $part->scopeKey() }}" aria-label="{{ __('Select :name', ['name' => $row['name'].' '.$summary]) }}">
                @endif
                <button type="button" class="min-w-0 flex-1 py-1 text-start hover:text-blue-700" x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded">
                    <span class="flex flex-wrap items-center gap-2 font-medium">
                        {{ $row['name'] }}
                        @if ($row['excluded'] || ($part instanceof EstimateArea || $part instanceof EstimateLineItem) && $part->is_closet)
                            <span class="rounded bg-slate-100 px-2 py-1 text-xs">{{ $row['excluded'] ? __('Closet, taken out') : __('Closet') }}</span>
                        @endif
                        <flux:icon.chevron-down variant="micro" class="text-slate-400" x-bind:class="expanded && 'rotate-180'" />
                    </span>
                    @if ($summary || $part instanceof EstimateLineItem)
                        <span class="mt-1 block text-sm whitespace-pre-line text-slate-500">{{ $summary ?: $part->description }}</span>
                    @endif
                </button>
                <span @if ($section !== 'archived') x-show="prices" @endif @class(['py-1 text-end font-medium tabular-nums', 'line-through text-slate-400' => $row['excluded']])>{{ Money::format($row['cents'], showCents: true) }}</span>
                @if ($editable)
                    @include('partials.estimate-item-menu', ['target' => $part])
                @endif
            </div>
            <div x-show="expanded" x-cloak class="mx-3 mb-3 rounded-lg bg-slate-50 px-3 py-2 text-sm sm:mx-4">
                @if ($room)
                    <div class="flex flex-wrap items-center justify-between gap-2 py-1">
                        <span>{{ $room->shape->label() }} · {{ Decimal::plain($room->width) }} × {{ Decimal::plain($room->length) }} × {{ Decimal::plain($room->height) }} ft</span>
                        @if ($editable && $section !== 'archived')
                            <button type="button" class="py-1 font-medium text-blue-700" wire:click="editArea({{ $room->id }})">{{ __('Area Details') }}</button>
                        @endif
                    </div>
                    @foreach ($row['surfaces'] as $surfaceEntry)
                        @php
                            $surface = $surfaceEntry['part'];
                            $figure = $surfaceEntry['price'];
                            $rate = $surface->rateSnapshot();
                        @endphp
                        <div wire:key="detail-{{ $section }}-{{ $surface->id }}" class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 py-2">
                            <div class="min-w-0 flex-1 basis-44">
                                <strong>{{ $rate->customerName() }}</strong>
                                <div class="text-xs leading-5 text-slate-600">
                                    {{ $rate->name }}
                                    @if ($rate->usesCoats) · {{ trans_choice(':count coat|:count coats', $surface->coats) }} @endif
                                    @if ($surface->quantity) · {{ __('Qty :qty', ['qty' => Decimal::plain($surface->quantity)]) }} @endif
                                    @if ($surface->paint) · {{ data_get($surface->paint, 'name') }} @endif
                                    · {{ $figure->hours + $figure->prepHours }} {{ __('hr') }}
                                </div>
                            </div>
                            <div class="flex items-center gap-1">
                                <span @if ($section !== 'archived') x-show="prices" @endif>{{ Money::format($figure->totalCents(), showCents: true) }}</span>
                                @if ($editable && $part instanceof EstimateArea && $section !== 'archived')
                                    @include('partials.estimate-item-menu', ['target' => $surface])
                                @endif
                            </div>
                        </div>
                    @endforeach
                    @if ($editable && $section !== 'archived' && $part instanceof EstimateArea)
                        <button type="button" wire:click="newSurface({{ $room->id }})" data-test="add-surface-{{ $room->id }}" class="flex items-center gap-2 py-2 font-medium text-blue-700"><flux:icon.plus variant="micro" />{{ __('Add Substrate') }}</button>
                    @endif
                @elseif ($part instanceof EstimateLineItem)
                    {{ $part->pricing->label() }}
                    @if ($part->quantity) · {{ __('Qty :qty', ['qty' => Decimal::plain($part->quantity)]) }} @endif
                    @if ($part->hours) · {{ Decimal::plain($part->hours) }} {{ __('hr') }} @endif
                @endif
            </div>
        </div>
    @endforeach
@endforeach
