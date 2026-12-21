@use('App\Support\Projects\EstimateWorkOrder')
@use('App\Enums\RateMeasure')

@php
    $work = $this->draftWorkOrder;
    $job = $this->estimate;
@endphp

<section x-data="{ view: 'areas', products: true, hours: true, total: true }" data-test="estimate-work-order" class="text-sm wrap-anywhere">
    <header class="flex flex-wrap items-start justify-between gap-3 border-b border-slate-200 p-5 sm:min-h-[140px] lg:min-h-[172px] lg:p-9">
        <div class="flex flex-wrap items-start gap-6">
            <img src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}" class="size-24 object-contain">
            <div class="min-w-0 flex-1">
                <div class="text-lg font-medium">{{ __('Banana Painting') }} {{ $job->location->name }}</div>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-slate-500">
                    <flux:icon.map-pin variant="micro" /> {{ $job->estimate_type->label() }}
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
        <div class="min-w-0 space-y-3 lg:space-y-7 p-4 lg:p-7">
            @include('partials.estimate-note', ['field' => 'crew_note', 'placeholder' => __('Add Crew Note'), 'icon' => 'clipboard-document-list'])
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
            <div x-show="products || $wire.noteField === 'product_description'" class="space-y-3">
                @include('partials.estimate-note', ['field' => 'product_description', 'placeholder' => __('Add Product Description'), 'icon' => 'paint-brush', 'hasProducts' => $work->products !== []])
                @foreach ($work->products as $product => $gallons)
                    <div wire:key="estimate-product-{{ $loop->index }}" class="leading-tight">
                        <div>{{ $product }}</div>
                        <span>({{ __('Estimated: :amount gal', ['amount' => ceil($gallons)]) }})</span>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="min-w-0 p-4 lg:p-7">
            <div class="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-2 lg:pb-6">
                <span class="min-w-[96px] sm:min-w-[120px] text-slate-500">{{ __('Total hours') }}</span>
                <span x-show="total" class="text-lg font-medium tabular-nums" data-test="work-order-hours">{{ EstimateWorkOrder::quantity($work->hours) }} <span class="text-sm font-normal text-slate-500">{{ __('hrs') }}</span></span>
                <button type="button" class="ml-auto inline-flex items-center gap-1 rounded-md px-1 py-2 text-[13px] text-slate-600 hover:bg-slate-100" x-on:click="total = !total" x-bind:aria-pressed="total" aria-label="{{ __('Show total hours') }}">
                    <flux:icon.eye-slash variant="micro" x-show="total" /><flux:icon.eye variant="micro" x-show="!total" x-cloak />
                    <span x-text="total ? '{{ __('Hide') }}' : '{{ __('Show') }}'"></span>
                </button>
            </div>
            <dl class="grid grid-cols-[96px_minmax(0,1fr)] sm:grid-cols-[120px_minmax(0,1fr)] gap-x-2 gap-y-2 lg:gap-y-4 pt-3 lg:pt-7">
                <dt class="text-slate-500">{{ __('Sales Rep') }}</dt><dd>{{ $job->created_by_name }}</dd>
                <dt class="text-slate-500">{{ __('Job Address') }}</dt><dd class="flex items-start gap-2"><flux:icon.map-pin variant="micro" class="mt-0.5 shrink-0" />{{ $job->proposal?->property?->address ?? $job->lead->property?->address ?? $job->lead->inquiry_address ?? '—' }}</dd>
                <dt class="text-slate-500">{{ __('Contact') }}</dt><dd class="flex items-start gap-2"><flux:icon.user variant="micro" class="mt-0.5 shrink-0" />{{ $customer }}</dd>
            </dl>
            @if ($work->dimensions !== [])
                <dl class="mt-3 lg:mt-7 grid grid-cols-[96px_minmax(0,1fr)] sm:grid-cols-[120px_minmax(0,1fr)] gap-x-2 border-t border-slate-200 pt-3 lg:pt-7" data-test="work-order-dimensions">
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

    <div class="space-y-3 p-4 lg:space-y-6 lg:p-5">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-2" role="group" aria-label="{{ __('Work order view') }}">
                @foreach (['all' => __('All'), 'areas' => __('Areas'), 'substrates' => __('Substrates')] as $key => $name)
                    <button wire:key="crew-view-{{ $key }}" type="button" x-on:click="view = '{{ $key }}'" x-bind:aria-pressed="view === '{{ $key }}'" class="inline-flex items-center gap-1.5 min-h-7 rounded-full border border-slate-300 px-3 hover:bg-slate-50 aria-pressed:bg-slate-100">
                        @if ($key === 'areas')
                            <flux:icon.cube variant="micro" />
                        @elseif ($key === 'substrates')
                            <flux:icon.squares-2x2 variant="micro" />
                        @endif
                        {{ $name }}
                    </button>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" class="inline-flex items-center gap-1.5 rounded-md px-2 py-2 hover:bg-slate-100" x-on:click="products = !products" x-bind:aria-pressed="products">
                    <flux:icon.eye-slash variant="micro" x-show="products" /><flux:icon.eye variant="micro" x-show="!products" x-cloak />
                    <span x-text="products ? '{{ __('Hide all products') }}' : '{{ __('Show all products') }}'"></span>
                </button>
                <button type="button" class="inline-flex items-center gap-1.5 rounded-md px-2 py-2 hover:bg-slate-100" x-on:click="hours = !hours; total = hours" x-bind:aria-pressed="hours">
                    <flux:icon.clock variant="micro" />
                    <span x-text="hours ? '{{ __('Hide all hours') }}' : '{{ __('Show all hours') }}'"></span>
                </button>
            </div>
        </div>

        @foreach (['areas' => __('Areas'), 'substrates' => __('Substrates')] as $key => $heading)
            <section wire:key="crew-{{ $key }}" x-show="view === 'all' || view === '{{ $key }}'" class="space-y-3" @if ($key === 'substrates') x-cloak @endif>
                <h3 class="flex items-center gap-2 text-base font-medium">
                    <flux:icon :name="$key === 'areas' ? 'cube' : 'squares-2x2'" variant="micro" />{{ $heading }}
                </h3>
                <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
                    @forelse ($work->{$key} as $card)
                        <article wire:key="crew-{{ $key }}-{{ $loop->index }}" x-data="{ compact: false, open: true }" x-bind:class="compact ? '' : 'lg:col-span-2'" class="min-w-0 overflow-hidden rounded-lg border border-slate-200">
                            <div class="flex items-center gap-1 bg-(--quote-pale) px-4 py-1">
                                <button type="button" class="flex min-w-0 flex-1 items-center gap-2 py-2 text-left text-[15px] font-medium" x-on:click="open = !open" x-bind:aria-expanded="open">
                                    <span>{{ $card['title'] }} @if ($card['dimensions'])<span class="text-sm font-normal text-slate-500">({{ str_replace(' × ', '×', $card['dimensions']) }})</span>@endif</span>
                                    <flux:icon.chevron-down variant="micro" class="ms-auto" x-bind:class="open ? '' : '-rotate-90'" />
                                </button>
                                <button type="button" class="hidden rounded-md p-2 hover:bg-slate-200 lg:block" x-on:click="compact = !compact" x-bind:aria-pressed="compact" aria-label="{{ __('Half width for :name', ['name' => $card['title']]) }}">
                                    <flux:icon.view-columns variant="micro" />
                                </button>
                            </div>
                            <div x-show="open" class="divide-y divide-slate-100">
                                @foreach ($card['rows'] as $row)
                                    <div wire:key="crew-{{ $key }}-{{ $loop->parent->index }}-{{ $loop->index }}" class="flex flex-wrap justify-between gap-3 border-t border-slate-200 p-4 text-[15px]">
                                        <div class="min-w-0 space-y-1">
                                            <div class="font-medium">{{ $row['label'] }} @if ($row['detail'])({{ $row['detail'] }})@endif</div>
                                            @if ($row['rate'])
                                                <p>{{ $row['rate'] }}</p>
                                            @endif
                                            @if (filled($row['description'] ?? null))
                                                <div class="estimate-prose">{{ \App\Support\Pricing\EstimateText::html($row['description']) }}</div>
                                            @endif
                                            @foreach ($row['products'] as $product)
                                                <p x-show="products">{{ $product['name'] }} - {{ EstimateWorkOrder::quantity($product['gallons']) }} {{ __('gal') }}</p>
                                            @endforeach
                                            @if ($row['coats'])
                                                <p class="text-slate-600">{{ __('Coats') }}: {{ $row['coats'] }}</p>
                                            @endif
                                        </div>
                                        <div x-show="hours" class="tabular-nums">
                                            {{ EstimateWorkOrder::quantity($row['hours']) }} {{ __('hr') }}
                                            @if ($row['prep'] > 0)
                                                <p class="text-xs text-slate-500">{{ __('Includes :hours hr prep', ['hours' => EstimateWorkOrder::quantity($row['prep'])]) }}</p>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                                @if (filled($card['description'] ?? null))
                                    <div class="estimate-prose px-4 py-3">{{ \App\Support\Pricing\EstimateText::html($card['description'], links: false) }}</div>
                                @endif
                            </div>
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
