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
            $openRoom = $kind === 'surface' && ! $bySubstrate;
            $summary = collect($row['surfaces'])->map(fn ($value) => $value['part']->rateSnapshot()->customerName())->implode(' · ');
        @endphp
        <div class="border-b border-slate-200 last:border-b-0" wire:key="work-{{ $section }}-{{ (int) $bySubstrate }}-{{ $part->scopeKey() }}" x-data="{ expanded: false }" data-test="{{ $kind }}-{{ $part->id }}">
            <div class="flex items-start gap-2 px-3 py-3 sm:px-4">
                @if ($editable && $section !== 'archived')
                    <input type="checkbox" class="mt-2 size-4 shrink-0 rounded border-slate-300 accent-blue-600" wire:model="selectedWork" value="{{ $part->scopeKey() }}" aria-label="{{ __('Select :name', ['name' => $row['name'].' '.$summary]) }}">
                @endif
                <button type="button" class="min-w-0 flex-1 py-1 text-start text-[15px] hover:text-blue-700" data-test="open-{{ $kind }}-{{ $part->id }}"
                    @if ($editable && $section !== 'archived')
                        @if ($openRoom)
                            wire:click="editArea({{ $room->id }}, {{ $part->id }})"
                        @else
                            wire:click="{{ match ($kind) { 'area' => 'editArea', 'surface' => 'editSurface', default => 'editLineItem' } }}({{ $part->id }})"
                        @endif
                    @else
                        x-on:click="expanded = !expanded" x-bind:aria-expanded="expanded"
                    @endif>
                    <span class="flex flex-wrap items-center gap-2 font-medium">
                        {{ $row['name'] }}
                        @if ($row['excluded'] || ($part instanceof EstimateArea || $part instanceof EstimateLineItem) && $part->is_closet)
                            <span class="rounded bg-slate-100 px-2 py-1 text-xs">{{ $row['excluded'] ? __('Closet, taken out') : __('Closet') }}</span>
                        @endif

                    </span>
                    @if ($summary)
                        <span class="mt-1 block text-[15px] leading-[1.45] text-slate-600">{{ $summary }}</span>
                    @endif
                    @foreach ($row['surfaces'] as $surfaceEntry)
                        @if (filled($description = $surfaceEntry['part']->viewDescription($bySubstrate)))
                            <span class="estimate-prose block max-w-[65ch] text-[15px] leading-[1.45] text-slate-600">{{ \App\Support\Pricing\EstimateText::html($description, links: false) }}</span>
                        @endif
                    @endforeach
                    @if (! ($part instanceof EstimateSurface) && filled($part->description))
                        <span class="estimate-prose block max-w-[65ch] text-[15px] leading-[1.45] text-slate-600">{{ \App\Support\Pricing\EstimateText::html($part->description, links: false) }}</span>
                    @endif
                </button>
                <span @if ($section !== 'archived') x-show="prices" @endif @class(['py-1 text-end text-[15px] font-medium tabular-nums', 'line-through text-slate-400' => $row['excluded']])>{{ Money::format($row['cents'], showCents: true) }}</span>
                @if ($editable)
                    @include('partials.estimate-item-menu', ['target' => $part])
                @endif
            </div>
            @if (! $editable || $section === 'archived')
                <div x-show="expanded" x-cloak class="mx-3 mb-3 rounded-lg bg-slate-50 px-3 py-2 text-sm sm:mx-4">
                    @if ($room)
                        <div class="flex flex-wrap items-center justify-between gap-2 py-1">
                            <span>{{ $room->shape->label() }} · {{ Decimal::plain($room->width) }} × {{ Decimal::plain($room->length) }} × {{ Decimal::plain($room->height) }} ft</span>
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
                                        @foreach ($surface->productRows() as $product) · {{ $product['paint']['name'] }} @endforeach
                                        · {{ $figure->hours + $figure->prepHours }} {{ __('hr') }}
                                    </div>
                                </div>
                                <div class="flex items-center gap-1">
                                    <span @if ($section !== 'archived') x-show="prices" @endif>{{ Money::format($figure->totalCents(), showCents: true) }}</span>
                                </div>
                            </div>
                        @endforeach
                    @elseif ($part instanceof EstimateLineItem)
                        {{ $part->pricing->label() }}
                        @if ($part->quantity) · {{ __('Qty :qty', ['qty' => Decimal::plain($part->quantity)]) }} @endif
                        @if ($part->hours) · {{ Decimal::plain($part->hours) }} {{ __('hr') }} @endif
                    @endif
                </div>
            @endif
        </div>
    @endforeach
@endforeach
