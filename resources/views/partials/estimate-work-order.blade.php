@use('App\Support\Projects\EstimateWorkOrder')
@use('App\Enums\RateMeasure')

@php
    $work = $this->draftWorkOrder;
    $job = $this->estimate;
    $groups = ['areas' => __('Areas'), 'substrates' => __('Substrates')];
    $hourModes = ['all' => __('Show all hours'), 'totals' => __('Hide item hours'), 'none' => __('Hide all hours')];
@endphp

<section x-data="{
    view: 'areas', products: true, hourMode: 'all', total: true, hidden: [], showHidden: false,
    hideCard(id) {
        this.hidden.push(id)
        this.$nextTick(() => this.$refs.hiddenItems.focus({ preventScroll: true }))
    },
    restoreCard(id) {
        this.hidden = this.hidden.filter(key => key !== id)
        if (this.view !== 'all') this.view = id.split('-')[1]
        if (!this.hidden.length) this.showHidden = false
        this.$nextTick(() => document.getElementById(id)?.focus())
    }
}" data-test="estimate-work-order" class="text-sm wrap-anywhere [--color-slate-500:var(--quote-muted)]">
    <header class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 p-5 sm:min-h-[140px] lg:min-h-[172px] lg:p-9">
        <div class="flex flex-wrap items-start gap-6">
            <img src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}" class="size-24 object-contain">
            <div class="min-w-0 flex-1">
                <div class="text-lg font-medium">{{ __('Banana Painting') }} {{ $job->location->name }}</div>
                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <flux:icon.map-pin variant="micro" /> {{ $job->location->name }}
                    <flux:icon.calendar-days variant="micro" class="ms-2" />{{ $job->created_at?->timezone(config('app.display_timezone'))->format('M j') }}
                </div>
            </div>
        </div>
        <div class="sm:text-right">
            <h2 class="text-lg font-medium">{{ __('Work Order') }}</h2>
            <p class="mt-2 text-xs text-slate-500">{{ __('ID :id', ['id' => $job->id]) }}</p>
        </div>
    </header>

    <div class="grid divide-y divide-slate-200 border-b border-slate-200 lg:grid-cols-2 lg:divide-x lg:divide-y-0">
        <div class="min-w-0 space-y-3 p-4 lg:space-y-8 lg:p-7">
            @include('partials.estimate-note', ['field' => 'crew_note', 'placeholder' => __('Add Crew Note'), 'icon' => 'document-text'])
            @foreach ($this->option->includedAreas() as $area)
                @if (filled($area->crew_note))
                    <section wire:key="crew-note-{{ $area->id }}">
                        <h3 class="font-medium">{{ $area->name }}</h3>
                        <div class="estimate-prose mt-1">{{ \App\Support\Pricing\EstimateText::html($area->crew_note) }}</div>
                    </section>
                @endif
                @foreach ($area->surfaces->filter->isIncluded() as $surface)
                    @if ($instructions = $surface->crewInstructions())
                        <section wire:key="crew-instructions-{{ $surface->id }}">
                            <h3 class="font-medium">{{ $area->name }} · {{ $surface->rateSnapshot()->name }}</h3>
                            <div class="estimate-prose mt-1 whitespace-pre-line">{{ \App\Support\Pricing\EstimateText::html($instructions) }}</div>
                        </section>
                    @endif
                @endforeach
            @endforeach
            @foreach ($this->option->workOrderItems() as $item)
                @if (filled($item->crew_note))
                    <section wire:key="crew-line-note-{{ $item->id }}">
                        <h3 class="font-medium">{{ $item->name }}</h3>
                        <div class="estimate-prose mt-1">{{ \App\Support\Pricing\EstimateText::html($item->crew_note) }}</div>
                    </section>
                @endif
            @endforeach
            <div x-show="products || $wire.noteField === 'product_description'">
                @include('partials.estimate-note', ['field' => 'product_description', 'placeholder' => __('Add Product Description'), 'icon' => 'paint-brush', 'hasProducts' => $work->products !== []])
                @if ($work->products !== [])
                    <ul class="mt-3 leading-tight">
                        @foreach ($work->products as $product => $gallons)
                            <li wire:key="estimate-product-{{ $loop->index }}">{{ $product }} ({{ __('Estimated: :amount gal', ['amount' => ceil($gallons)]) }})</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
        <div class="min-w-0 p-4 lg:p-7">
            <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-2 lg:pb-6">
                <span class="min-w-[96px] sm:min-w-[120px] text-slate-500">{{ __('Total hours') }}</span>
                <span x-show="total" class="text-lg font-medium tabular-nums" data-test="work-order-hours">{{ EstimateWorkOrder::quantity($work->hours) }} <span class="text-sm font-normal text-slate-500">{{ __('hrs') }}</span></span>
                <button type="button" class="ml-auto inline-flex items-center gap-1 rounded-md py-2 text-[13px] font-medium text-slate-500 hover:bg-slate-100 print:hidden" x-on:click="total = !total" x-bind:aria-pressed="total" aria-label="{{ __('Show total hours') }}">
                    <flux:icon.eye-slash variant="outline" class="size-4" x-show="total" /><flux:icon.eye variant="outline" class="size-4" x-show="!total" x-cloak />
                    <span x-text="total ? '{{ __('Hide') }}' : '{{ __('Show') }}'"></span>
                </button>
            </div>
            <dl class="grid grid-cols-[96px_minmax(0,1fr)] sm:grid-cols-[120px_minmax(0,1fr)] gap-x-2 gap-y-2 lg:gap-y-4 pt-3 lg:pt-6">
                <dt class="text-slate-500">{{ __('Sales Rep') }}</dt>
                <dd class="flex items-start gap-2">
                    @if ($job->created_by_name)
                        <span aria-hidden="true" class="grid size-5 shrink-0 place-items-center rounded-full bg-slate-700 text-[10px] font-medium text-white">{{ \Illuminate\Support\Str::substr(\Illuminate\Support\Str::initials($job->created_by_name, true), 0, 2) }}</span>
                    @endif
                    {{ $job->created_by_name }}
                </dd>
                <dt class="text-slate-500">{{ __('Job Address') }}</dt><dd class="flex items-start gap-2"><flux:icon.map-pin variant="outline" class="mt-0.5 size-4 shrink-0 text-slate-500" />{{ $job->proposal?->property?->address ?? $job->lead->property?->address ?? $job->lead->inquiry_address ?? '—' }}</dd>
                <dt class="text-slate-500">{{ __('Contact') }}</dt><dd class="flex items-start gap-2"><flux:icon.user variant="outline" class="mt-0.5 size-4 shrink-0 text-slate-500" />{{ $customer }}</dd>
            </dl>
            @if ($work->dimensions !== [])
                <dl class="mt-3 lg:mt-6 grid grid-cols-[96px_minmax(0,1fr)] sm:grid-cols-[120px_minmax(0,1fr)] gap-x-2 border-t border-slate-200 pt-3 lg:pt-6" data-test="work-order-dimensions">
                    <dt class="text-slate-500">{{ __('Dimensions') }}</dt>
                    <dd class="flex flex-wrap items-start gap-x-4 gap-y-2">
                        @foreach ($work->dimensions as $measurement => $amount)
                            @php($measure = RateMeasure::from($measurement))
                            <span class="inline-flex flex-wrap items-center gap-1">
                                <flux:icon.arrows-pointing-out variant="micro" class="me-1 text-slate-500" />
                                <span class="text-slate-500">{{ match ($measure) {
                                    RateMeasure::WallArea => __('Walls'),
                                    RateMeasure::CeilingArea => __('Ceiling'),
                                    RateMeasure::FloorArea => __('Floor'),
                                    default => __('Linear'),
                                } }}</span>
                                {{ EstimateWorkOrder::quantity($amount) }} {{ $measure->unit() }}
                            </span>
                        @endforeach
                    </dd>
                </dl>
            @endif
        </div>
    </div>

    <div class="space-y-3 p-4 lg:space-y-5 lg:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3 print:hidden">
            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Work order view') }}">
                @foreach (['all' => __('All'), 'areas' => __('Areas'), 'substrates' => __('Substrates')] as $key => $name)
                    <button wire:key="crew-view-{{ $key }}" type="button" x-on:click="view = '{{ $key }}'" x-bind:aria-pressed="view === '{{ $key }}'" class="inline-flex min-h-7 items-center gap-1.5 rounded-full border border-(--quote-border) px-3 text-[13px] text-slate-500 hover:bg-slate-50 aria-pressed:bg-[#e7ecf2] aria-pressed:text-(--quote-ink)">
                        @if ($key === 'areas')
                            <flux:icon.cube variant="outline" class="size-4" />
                        @elseif ($key === 'substrates')
                            <flux:icon.table-cells variant="outline" class="size-4" />
                        @endif
                        {{ $name }}
                    </button>
                @endforeach
            </div>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 text-[13px] font-medium text-(--quote-muted)">
                <button type="button" x-show="hidden.length" x-cloak x-ref="hiddenItems" data-test="crew-hidden"
                    aria-controls="crew-hidden-items" x-bind:aria-expanded="showHidden" x-on:click="showHidden = !showHidden"
                    x-on:keydown.escape="showHidden = false"
                    class="inline-flex min-h-7 items-center gap-1 rounded-md px-2 py-1 hover:bg-slate-100 aria-expanded:bg-[#e7ecf2]">
                    <flux:icon.eye-slash class="size-4" /><span>{{ __('Hidden items') }} (<span x-text="hidden.length"></span>)</span>
                </button>
                <span x-show="hidden.length" x-cloak aria-hidden="true" class="hidden h-3 border-s border-slate-300 sm:block"></span>
                <button type="button" class="inline-flex min-h-7 items-center gap-1.5 rounded-md px-2 py-1 hover:bg-slate-100" x-on:click="products = !products" x-bind:aria-pressed="products" data-test="crew-products">
                    <flux:icon.eye-slash variant="outline" class="size-4" x-show="products" /><flux:icon.eye variant="outline" class="size-4" x-show="!products" x-cloak />
                    <span x-text="products ? '{{ __('Hide all products') }}' : '{{ __('Show all products') }}'"></span>
                </button>
                <span aria-hidden="true" class="hidden h-3 border-s border-slate-300 sm:block"></span>
                <flux:dropdown position="bottom" align="end">
                    <button type="button" data-test="crew-hours-menu" class="group inline-flex min-h-7 items-center gap-1.5 rounded-md px-2 py-1 hover:bg-slate-100">
                        <flux:icon.eye variant="outline" class="size-4" />
                        <span x-text="(@js($hourModes))[hourMode]"></span>
                        <span aria-hidden="true" class="ms-1 border-x-[5px] border-t-[6px] border-x-transparent group-aria-expanded:rotate-180"></span>
                    </button>
                    <flux:menu class="estimate-action-menu min-w-[218px]! rounded-xl! border-(--quote-border)! p-1.5! shadow-none! [&_svg]:size-4! [&_svg]:text-slate-500!">
                        @foreach ($hourModes as $mode => $label)
                            <flux:menu.item wire:key="crew-mode-{{ $mode }}" :icon="$mode === 'all' ? 'eye' : 'eye-slash'"
                                x-on:click="hourMode = '{{ $mode }}'" x-bind:class="hourMode === '{{ $mode }}' && 'bg-(--quote-pale)'"
                                data-test="crew-hours-{{ $mode }}">{{ $label }}</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            </div>
        </div>

        <section id="crew-hidden-items" x-show="showHidden && hidden.length" x-cloak
            x-on:keydown.escape.stop="showHidden = false; $refs.hiddenItems.focus()" class="overflow-hidden rounded-[10px] border border-(--quote-border) print:hidden">
            <h3 class="flex min-h-11 items-center gap-2 bg-[#e7ecf2] px-4 py-2 text-[15px] font-medium">
                <flux:icon.eye-slash class="size-4" /><span>{{ __('Hidden items') }} (<span x-text="hidden.length"></span>)</span>
            </h3>
            @foreach ($groups as $key => $heading)
                <div wire:key="crew-hidden-{{ $key }}" x-show="hidden.some(id => id.startsWith('crew-{{ $key }}-'))" class="p-4">
                    <h4 class="mb-3 flex items-center gap-2 text-base text-slate-500"><flux:icon :name="$key === 'areas' ? 'cube' : 'table-cells'" variant="outline" class="size-4" />{{ $heading }}</h4>
                    @foreach ($work->{$key} as $card)
                        @php($id = 'crew-'.$key.'-'.$loop->index)
                        <div wire:key="hidden-{{ $id }}" x-show="hidden.includes('{{ $id }}')" class="flex items-center justify-between gap-2 text-[15px]">
                            <span>{{ $card['title'] }} @if ($card['dimensions'])({{ str_replace([' × ', ' '], ['×', ''], $card['dimensions']) }})@endif</span>
                            <button type="button" class="inline-flex items-center gap-1 rounded p-1 text-sm hover:bg-slate-100" data-test="restore-{{ $id }}"
                                x-on:click="restoreCard('{{ $id }}')" aria-label="{{ __('Restore :name', ['name' => $card['title']]) }}">
                                <flux:icon.arrow-uturn-left class="size-4" />{{ __('Restore') }}
                            </button>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </section>

        @foreach ($groups as $key => $heading)
            <section wire:key="crew-{{ $key }}" x-show="view === 'all' || view === '{{ $key }}'" class="space-y-3" @if ($key === 'substrates') x-cloak @endif>
                <h3 class="flex items-center gap-2 text-base font-medium">
                    <flux:icon :name="$key === 'areas' ? 'cube' : 'table-cells'" variant="outline" class="size-4 text-slate-500" />{{ $heading }}
                </h3>
                <div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-2"
                    x-data="{
                        order: @js(array_keys($work->{$key})), dragging: null, announcement: '',
                        adjacent(index, direction) {
                            const shown = this.order.filter(i => !this.hidden.includes('crew-{{ $key }}-' + i))
                            return shown[shown.indexOf(index) + direction]
                        },
                        move(index, target) {
                            const from = this.order.indexOf(index)
                            const to = this.order.indexOf(target)
                            if (from < 0 || to < 0 || from === to) return
                            this.order.splice(from, 1)
                            this.order.splice(to, 0, index)
                            this.announcement = '{{ __('Card moved to position') }} ' + (to + 1)
                        }
                    }">
                    <span class="sr-only" role="status" x-text="announcement"></span>
                    @forelse ($work->{$key} as $card)
                        @php($id = 'crew-'.$key.'-'.$loop->index)
                        <article wire:key="{{ $id }}" id="{{ $id }}" tabindex="-1" x-data="{ compact: false, index: {{ $loop->index }} }"
                            x-show="!hidden.includes('{{ $id }}')" x-bind:class="compact ? '' : 'lg:col-span-2'"
                            x-bind:style="{ order: order.indexOf(index) }"
                            x-on:dragover="if (dragging !== null) $event.preventDefault()"
                            x-on:drop.prevent="move(dragging, index); dragging = null"
                            class="group/card min-w-0 scroll-mt-28 overflow-hidden rounded-[10px] border border-(--quote-border) text-[15px] hover:bg-(--quote-backdrop) focus-within:bg-(--quote-backdrop)">
                            <div class="relative flex min-h-11 items-center gap-1 bg-(--quote-pale) px-4 py-1">
                                <h4 class="min-w-0 flex-1 font-medium">
                                    {{ $card['title'] }}
                                    @if ($card['dimensions'])
                                        <span @class(['font-normal text-slate-500' => $key === 'areas'])>({{ str_replace([' × ', ' '], ['×', ''], $card['dimensions']) }})</span>
                                    @endif
                                </h4>
                                <div class="flex items-center text-slate-500 pointer-fine:opacity-0 group-hover/card:opacity-100! group-focus-within/card:opacity-100! has-aria-expanded:opacity-100! print:hidden">
                                    @if (count($work->{$key}) > 1)
                                        <flux:dropdown position="bottom" align="center">
                                            <button type="button" draggable="true" data-test="move-{{ $id }}"
                                                class="cursor-grab rounded-md bg-(--quote-pale) p-2 hover:bg-slate-200 active:cursor-grabbing"
                                                x-bind:class="!compact && 'lg:absolute lg:top-1/2 lg:left-1/2 lg:-translate-1/2'"
                                                x-on:dragstart="dragging = index; $event.dataTransfer.setData('text/plain', '{{ $id }}')"
                                                x-on:dragend="dragging = null"
                                                x-on:keydown.up.prevent.stop="move(index, adjacent(index, -1))"
                                                x-on:keydown.down.prevent.stop="move(index, adjacent(index, 1))"
                                                aria-label="{{ __('Move :name', ['name' => $card['title']]) }}" title="{{ __('Move card') }}">
                                                <flux:icon.bars-2 class="size-4" />
                                            </button>
                                            <flux:menu class="estimate-action-menu">
                                                <flux:menu.item icon="arrow-up" x-bind:disabled="adjacent(index, -1) === undefined" x-on:click="move(index, adjacent(index, -1))">{{ __('Move up') }}</flux:menu.item>
                                                <flux:menu.item icon="arrow-down" x-bind:disabled="adjacent(index, 1) === undefined" x-on:click="move(index, adjacent(index, 1))">{{ __('Move down') }}</flux:menu.item>
                                            </flux:menu>
                                        </flux:dropdown>
                                    @endif
                                    <button type="button" class="rounded-md p-2 hover:bg-slate-200" data-test="hide-{{ $id }}"
                                        x-on:click="hideCard('{{ $id }}')" aria-label="{{ __('Hide card') }}" title="{{ __('Hide card') }}">
                                        <flux:icon.eye-slash variant="outline" class="size-4" />
                                    </button>
                                    <button type="button" class="hidden rounded-md p-2 hover:bg-slate-200 lg:block" data-test="resize-{{ $id }}"
                                        x-on:click="compact = !compact" x-bind:aria-pressed="compact"
                                        x-bind:aria-label="compact ? '{{ __('Make card full width') }}' : '{{ __('Make card half width') }}'"
                                        x-bind:title="compact ? '{{ __('Make card full width') }}' : '{{ __('Make card half width') }}'">
                                        <flux:icon.arrows-pointing-in class="size-4" x-show="!compact" />
                                        <flux:icon.arrows-pointing-out class="size-4" x-show="compact" x-cloak />
                                    </button>
                                    <span aria-hidden="true" x-show="hourMode !== 'none'" class="me-0.5 h-4 border-s border-slate-300"></span>
                                </div>
                                <span class="text-slate-500" x-show="hourMode !== 'none'">{{ __('hr') }}</span>
                            </div>
                            <div class="divide-y divide-slate-200 border-t border-(--quote-border) px-4">
                                @foreach ($card['rows'] as $row)
                                    @php($materialsOnly = ($card['line'] ?? false) && $row['label'] === __('Line item') && $row['products'] !== [])
                                    <div wire:key="{{ $id }}-row-{{ $loop->index }}" class="flex items-start justify-between gap-3 py-4">
                                        <div @class(['min-w-0 leading-[22px]', 'space-y-1' => ! $materialsOnly])
                                            @if ($materialsOnly) x-bind:class="products && hourMode === 'all' && 'pt-[22px]'" @endif>
                                            <div class="font-medium" @if ($materialsOnly) x-show="!products" x-cloak @endif>
                                                {{ $row['label'] }} @if ($row['detail'])({{ str_replace(' ', '', $row['detail']) }})@endif
                                            </div>
                                            @if ($row['rate'])
                                                <p>{{ $row['rate'] }}</p>
                                            @endif
                                            @foreach ($row['products'] as $product)
                                                <p wire:key="{{ $id }}-product-{{ $loop->parent->index }}-{{ $loop->index }}" x-show="products">{{ $product['name'] }} - {{ ($card['line'] ?? false) ? EstimateWorkOrder::quantity($product['gallons']) : number_format($product['gallons'], 2) }} {{ __('gal') }}</p>
                                            @endforeach
                                            @if ($row['coats'])
                                                <p>{{ __('Coats') }}: {{ $row['coats'] }}</p>
                                            @endif
                                            @if (filled($row['description'] ?? null))
                                                <div class="estimate-prose">{{ \App\Support\Pricing\EstimateText::html($row['description']) }}</div>
                                            @endif
                                            @if ($loop->last && filled($card['description'] ?? null))
                                                <div class="estimate-prose">{{ \App\Support\Pricing\EstimateText::html($card['description'], links: false) }}</div>
                                            @endif
                                        </div>
                                        <div x-show="hourMode === 'all'" class="shrink-0 text-right font-medium tabular-nums" data-test="crew-row-hours">
                                            {{ EstimateWorkOrder::quantity($row['hours']) }}
                                            @if ($row['prep'] > 0)
                                                <p class="text-xs text-slate-500">{{ __('Prep: :hours', ['hours' => EstimateWorkOrder::quantity($row['prep'])]) }}</p>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                            @if (isset($card['breakdown']))
                                @php($breakdown = $card['breakdown'])
                                <div x-show="hourMode !== 'none'" class="m-1 flex flex-wrap items-center gap-x-4 gap-y-1 rounded border border-(--quote-border) bg-white px-4 py-2.5 font-medium tabular-nums" data-test="crew-card-hours">
                                    <strong class="me-auto font-medium">{{ __('Total') }}</strong>
                                    <span>{{ __('Prep: :hours', ['hours' => EstimateWorkOrder::quantity($breakdown['prep'])]) }}</span>
                                    <span aria-hidden="true" class="hidden h-3 border-s border-slate-300 sm:block"></span>
                                    <span>{{ __('Painting: :hours', ['hours' => EstimateWorkOrder::quantity($breakdown['painting'])]) }}</span>
                                    <span aria-hidden="true" class="hidden h-3 border-s border-slate-300 sm:block"></span>
                                    <span>{{ __('Total: :hours', ['hours' => EstimateWorkOrder::quantity($breakdown['prep'] + $breakdown['painting'])]) }}</span>
                                </div>
                            @endif
                        </article>
                    @empty
                        <p class="col-span-full rounded-lg border border-dashed border-slate-300 p-5 text-center text-slate-500">{{ $key === 'areas' ? __('Add work to the estimate to build this order.') : __('No substrates included.') }}</p>
                    @endforelse
                </div>
            </section>
        @endforeach
        @include('partials.estimate-media-gallery', ['files' => \App\Support\Attachments\EstimateMedia::crew($this->option)])
    </div>
</section>

@if ($editable || ($job->isSettled() && auth()->user()->can('manageProposals', $job->lead)))
    @include('partials.estimate-work-order-options')
@endif
