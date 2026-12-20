@use('App\Support\Projects\EstimateWorkOrder')

@php
    $work = $this->draftWorkOrder;
    $job = $this->estimate;
@endphp

<section x-data="{ view: 'areas', products: true, hours: true, total: true }" data-test="estimate-work-order" class="text-sm text-slate-700 wrap-anywhere">
    <header class="flex flex-wrap items-start justify-between gap-5 border-b border-slate-200 p-5 sm:p-10">
        <div class="flex flex-wrap items-center gap-5">
            <img src="{{ asset('images/banana-painting-horizontal.png') }}" alt="{{ __('Banana Painting') }}" class="h-14 w-auto max-w-36 object-contain">
            <div>
                <div class="text-lg font-medium">{{ __('Banana Painting') }} · {{ $job->location->name }}</div>
                <div class="mt-2 flex flex-wrap items-center gap-2 text-slate-500">
                    {{ $job->estimate_type->label() }}
                    <flux:icon.calendar-days variant="micro" class="ms-2" />{{ $job->created_at?->timezone(config('app.display_timezone'))->format('M j, Y') }}
                </div>
            </div>
        </div>
        <div class="sm:text-right">
            <h2 class="text-lg font-medium">{{ __('Work Order') }}</h2>
            <p class="mt-1 text-slate-500">{{ __('ID :id', ['id' => $job->id]) }}</p>
            <span class="mt-2 inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1 text-xs"><span class="size-1.5 rounded-full bg-slate-400"></span>{{ __('Draft for review') }}</span>
        </div>
    </header>

    <div class="grid divide-y divide-slate-200 border-b border-slate-200 md:grid-cols-2 md:divide-x md:divide-y-0">
        <div class="min-w-0 space-y-5 p-5 sm:p-8">
            @include('partials.estimate-note', ['field' => 'crew_note', 'placeholder' => __('Add Crew Note'), 'icon' => 'clipboard-document-list'])
            <div x-show="products" class="space-y-2">
                @include('partials.estimate-note', ['field' => 'product_description', 'placeholder' => __('Add Product Description'), 'icon' => 'cube'])
                @foreach ($work->products as $product => $gallons)
                    <div wire:key="estimate-product-{{ $loop->index }}" class="flex flex-wrap justify-between gap-2">
                        <span>{{ $product }}</span>
                        <span class="text-slate-500">{{ __('Estimated :amount gal', ['amount' => ceil($gallons)]) }}</span>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="min-w-0 p-5 sm:p-8">
            <div class="flex flex-wrap items-center gap-3 border-b border-slate-200 pb-5">
                <span class="text-slate-500">{{ __('Total hours') }}</span>
                <span x-show="total" class="text-lg font-semibold tabular-nums" data-test="work-order-hours">{{ EstimateWorkOrder::quantity($work->hours) }} <span class="text-sm font-normal text-slate-500">{{ __('hrs') }}</span></span>
                <button type="button" class="ml-auto inline-flex items-center gap-1.5 rounded-md px-2 py-2 text-slate-600 hover:bg-slate-100" x-on:click="total = !total" x-bind:aria-pressed="total" aria-label="{{ __('Show total hours') }}">
                    <flux:icon.eye-slash variant="micro" x-show="total" /><flux:icon.eye variant="micro" x-show="!total" x-cloak />
                    <span x-text="total ? '{{ __('Hide') }}' : '{{ __('Show') }}'"></span>
                </button>
            </div>
            <dl class="grid grid-cols-[auto_1fr] gap-x-5 gap-y-4 pt-5">
                <dt class="text-slate-500">{{ __('Sales Rep') }}</dt><dd>{{ $job->created_by_name }}</dd>
                <dt class="text-slate-500">{{ __('Job Address') }}</dt><dd>{{ $job->proposal?->property?->address ?? $job->lead->property?->address ?? $job->lead->inquiry_address ?? '—' }}</dd>
                <dt class="text-slate-500">{{ __('Contact') }}</dt><dd>{{ $customer }}</dd>
            </dl>
        </div>
    </div>

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap gap-1" role="group" aria-label="{{ __('Work order view') }}">
                @foreach (['all' => __('All'), 'areas' => __('Areas'), 'substrates' => __('Substrates')] as $key => $name)
                    <button wire:key="crew-view-{{ $key }}" type="button" x-on:click="view = '{{ $key }}'" x-bind:aria-pressed="view === '{{ $key }}'" class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 px-3 py-2 hover:bg-slate-50 aria-pressed:bg-slate-100 aria-pressed:font-medium">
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
                <h3 class="flex items-center gap-2 font-medium">
                    <flux:icon :name="$key === 'areas' ? 'cube' : 'squares-2x2'" variant="micro" />{{ $heading }}
                </h3>
                <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
                    @forelse ($work->{$key} as $card)
                        <article wire:key="crew-{{ $key }}-{{ $loop->index }}" x-data="{ compact: false, open: true }" x-bind:class="compact ? '' : 'lg:col-span-2'" class="min-w-0 overflow-hidden rounded-lg border border-slate-200">
                            <div class="flex items-center gap-1 bg-slate-50 px-4 py-2">
                                <button type="button" class="flex min-w-0 flex-1 items-center gap-2 py-2 text-left font-medium" x-on:click="open = !open" x-bind:aria-expanded="open">
                                    <flux:icon.chevron-down variant="micro" x-bind:class="open ? '' : '-rotate-90'" />
                                    <span>{{ $card['title'] }} <span class="font-normal text-slate-500">{{ $card['dimensions'] }}</span></span>
                                </button>
                                <button type="button" class="hidden rounded-md p-2 hover:bg-slate-200 lg:block" x-on:click="compact = !compact" x-bind:aria-pressed="compact" aria-label="{{ __('Half width for :name', ['name' => $card['title']]) }}">
                                    <flux:icon.view-columns variant="micro" />
                                </button>
                            </div>
                            <div x-show="open" class="divide-y divide-slate-100">
                                @foreach ($card['rows'] as $row)
                                    <div wire:key="crew-{{ $key }}-{{ $loop->parent->index }}-{{ $loop->index }}" class="flex flex-wrap justify-between gap-3 border-t border-slate-200 p-4">
                                        <div class="min-w-0 space-y-1">
                                            <div class="font-medium">{{ $row['label'] }} <span class="font-normal text-slate-500">{{ $row['detail'] }}</span></div>
                                            @if ($row['product'])
                                                <p x-show="products">{{ $row['product'] }} · {{ EstimateWorkOrder::quantity($row['gallons']) }} {{ __('gal') }}</p>
                                            @endif
                                            @if ($row['coats'])
                                                <p class="text-slate-600">{{ __('Coats') }} · {{ $row['coats'] }}</p>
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
                            </div>
                        </article>
                    @empty
                        <p class="col-span-full rounded-lg border border-dashed border-slate-300 p-5 text-center text-slate-500">{{ $key === 'areas' ? __('Add work to the estimate to build this order.') : __('No substrates included.') }}</p>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>
</section>
