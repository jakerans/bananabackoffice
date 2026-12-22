@use('App\Enums\RateCalculation')
@use('App\Enums\RateMeasure')
@use('App\Support\Money')
@use('App\Support\Pricing\Decimal')
@use('App\Support\Pricing\RateSnapshot')
@use('App\Support\Projects\EstimateWorkOrder')

@php
    $otherAreas = $this->option->areas
        ->where('id', '!=', (int) $surfaceForm['area_id'])
        ->where('scope_status', '!=', 'archived')
        ->when($addingOption, fn ($areas) => $areas->where('scope_status', 'included'));
    $rateUnit = static function ($rate) {
        $unit = $rate->measure === RateMeasure::Count ? 'item' : $rate->measure->unit();

        return match ($rate->calculation) {
            RateCalculation::PricePerUnit => '$/'.$unit,
            RateCalculation::FixedHours => 'hrs',
            RateCalculation::HoursPerUnit => 'hrs/'.$unit,
            RateCalculation::UnitsPerHour => $rate->measure === RateMeasure::Count ? 'hrs/item' : $unit.'/hr',
        };
    };
    $groups = $this->categories->map(fn ($group) => [
        'id' => $group->id,
        'name' => $group->name,
        'rates' => $group->rates->map(function ($rate) use ($rateUnit) {
            $value = Decimal::plain($rate->values()[$rate->uses_coats ? $rate->default_coats - 1 : 0] ?? null);

            return ['id' => $rate->id, 'name' => $rate->name, 'counted' => $rate->measure === RateMeasure::Count, 'value' => $value === null ? '' : $value.' '.$rateUnit($rate)];
        }),
    ]);
@endphp

<flux:modal name="estimate-surface" class="quote-dialog estimate-substrate" :closable="false"
    x-data="{
        step: null, query: '', group: null, changing: false, selecting: false, formula: false,
        groups: @js($groups), productIndex: null, productSearch: '', currentSection: 'hours',
        browseProducts(index = null) {
            this.productIndex = index
            this.productSearch = ''
            this.step = 'products'
            const dialog = this.surfaceDialog
            this.$nextTick(() => requestAnimationFrame(() => {
                if (dialog.open && this.page === 'products') dialog.querySelector('[data-test=surface-product-search]').focus()
            }))
        },
        async pickProduct(id) {
            if (this.selecting) return
            const dialog = this.surfaceDialog
            this.selecting = true
            try {
                await this.$wire.chooseSurfaceProduct(id, this.productIndex)
                if (!dialog.open) return
                this.step = 'details'
                this.$nextTick(() => {
                    const rows = dialog.querySelectorAll('.substrate-product')
                    const row = this.productIndex === null ? rows[rows.length - 1] : rows[this.productIndex]
                    const fields = dialog.querySelector('.substrate-fields')
                    if (row && fields) {
                        const products = row.closest('section')
                        const first = products.getBoundingClientRect().top - (this.formula ? 148 : 16)
                        const last = row.getBoundingClientRect().bottom + 90 - fields.clientHeight
                        fields.scrollTop += Math.max(first, last) - fields.getBoundingClientRect().top
                    }
                    row?.querySelector('[data-product-edit]')?.focus({preventScroll: true})
                })
            } finally {
                this.selecting = false
            }
        },
        get surfaceDialog() { return this.$el.closest('[data-flux-modal]').querySelector('dialog') },
        get page() { return this.step ?? (this.$wire.surfaceForm.production_rate_id ? 'details' : 'categories') },
        matches(text) { return text.toLowerCase().includes(this.query.trim().toLowerCase()) },
        get categories() { return this.groups.filter(g => this.matches(g.name) || g.rates.some(r => this.matches(r.name))) },
        get rates() {
            if (!['rates', 'quantity'].includes(this.page)) return []
            const list = this.group?.rates ?? this.groups.flatMap(g => g.rates)
            if (this.page === 'quantity') return list.filter(r => r.id == this.$wire.surfaceForm.production_rate_id)
            return list.filter(r => this.matches(r.name + ' ' + r.value))
        },
        moveRate(direction) {
            const choices = [...this.$refs.ratePicker.querySelectorAll('input[type=search], button.quote-choice:enabled')].filter(el => el.offsetHeight)
            const index = choices.indexOf(document.activeElement)
            if (index !== -1) choices[(index + direction + choices.length) % choices.length].focus()
        },
        browse(group = null) {
            if (!group || this.matches(group.name)) this.query = ''
            this.group = group
            this.step = 'rates'
            const dialog = this.surfaceDialog
            if (document.activeElement?.matches(':focus-visible')) {
                this.$nextTick(() => dialog.querySelector('input[type=search]').focus({preventScroll: true}))
            }
        },
        changeRate() {
            this.changing = true
            const current = this.groups.find(g => g.id == this.$wire.surfaceForm.category_id)
            if (current) this.browse(current)
            else this.step = 'categories'
        },
        back() {
            this.query = ''
            if (this.page === 'quantity') this.step = 'rates'
            else if (this.page === 'rates') this.step = 'categories'
            else if (this.changing) this.step = 'details'
            else return this.surfaceDialog.close()
            this.$nextTick(() => {
                if (this.page === 'details') this.$refs.changeRate.focus()
                else this.$refs.ratePicker.querySelector('input[type=search]').focus()
            })
        },
        async selectRate(rate) {
            if (this.selecting) return
            const dialog = this.surfaceDialog
            this.selecting = true
            try {
                if (this.$wire.surfaceForm.production_rate_id != rate.id) await this.$wire.selectSurfaceRate(rate.id)
            } finally {
                this.selecting = false
            }
            if (!dialog.open || !this.$wire.surfaceForm.production_rate_id) return
            this.query = ''
            if (rate.counted && this.$wire.stagingSurface && this.$wire.roomIndex === null) {
                this.step = 'quantity'
                this.$nextTick(() => requestAnimationFrame(() => {
                    if (dialog.open && this.page === 'quantity') dialog.querySelector('[data-test=rate-quantity]').focus()
                }))
                return
            }
            this.step = 'details'
            this.$nextTick(() => {
                dialog.querySelector('.substrate-fields').scrollTop = 0
                dialog.querySelector('[data-test=surface-quantity]')?.focus()
            })
        }
    }"
    x-bind:class="{ 'quote-wide': page === 'details' }"
    x-on:surface-product-created.window="step = 'details'; $nextTick(() => $refs.materials.scrollIntoView({block: 'start'}))"
    x-on:close="step = null; query = ''; group = null; changing = false; formula = false; $el.querySelector('.substrate-fields').scrollTop = 0">
    <div x-show="!['details', 'products', 'custom'].includes(page)" x-cloak x-ref="ratePicker"
        x-on:keydown.right="if ($event.target.matches('button.quote-choice')) moveRate(1)"
        x-on:keydown.left="if ($event.target.matches('button.quote-choice')) moveRate(-1)"
        x-on:keydown.down.prevent="moveRate(1)" x-on:keydown.up.prevent="moveRate(-1)">
        <header class="quote-heading relative">
            <h2>{{ __('Select Rate') }}</h2>
            <flux:modal.close>
                <button type="button" class="absolute inset-y-0 end-4 grid w-8 place-items-center text-zinc-500 hover:text-zinc-900" aria-label="{{ __('Close') }}">
                    <flux:icon.x-mark class="size-5" />
                </button>
            </flux:modal.close>
        </header>
        <div class="px-4 pt-6 pb-10">
            <div x-show="page !== 'quantity'" class="mb-[17px] flex items-center gap-4">
                <label class="relative min-w-0 flex-1">
                    <flux:icon.magnifying-glass class="absolute top-2 left-2 size-5" />
                    <input type="search" x-model="query" data-test="surface-search" class="substrate-control ps-[45px]!"
                        x-bind:placeholder="page === 'rates' ? @js(__('Search rates')) : @js(__('Search surface categories'))"
                        aria-label="{{ __('Search surface categories and rates') }}">
                </label>
                <button type="button" class="substrate-outline" x-on:click="browse()" data-test="surface-all-rates">{{ __('All Rates') }}</button>
            </div>
            <div x-show="page === 'quantity'" class="mx-auto mb-12 max-w-[232px]" x-cloak>
                <label class="substrate-field">
                    {{ __('Quantity') }}
                    <input class="substrate-control" data-test="rate-quantity" inputmode="decimal"
                        wire:model="surfaceForm.quantity" x-on:keydown.enter.prevent="$refs.done.click()">
                </label>
                @if ($errors->has('surfaceForm.*'))
                    <div role="alert" class="text-sm text-red-700">{{ $errors->first('surfaceForm.*') }}</div>
                @endif
            </div>
            <div x-show="page === 'categories'" data-test="surface-category">
                <h3 class="mb-2">{{ __('Substrate Category') }}</h3>
                <div class="grid items-start gap-2 sm:grid-cols-2">
                    <template x-for="category in categories" x-bind:key="category.id">
                        <button type="button" class="quote-choice" x-text="category.name" x-on:click="browse(category)"></button>
                    </template>
                </div>
                <p x-show="!categories.length">{{ $groups->isEmpty() ? __('No rates are available for this estimate type.') : __('No matching rates.') }}</p>
            </div>
            <div x-show="page === 'rates' || page === 'quantity'" data-test="surface-rate">
                <h3 class="mb-2">{{ __('Rate') }}</h3>
                <div class="grid items-start gap-2 sm:grid-cols-2">
                    <template x-for="rate in rates" x-bind:key="rate.id">
                        <button type="button" class="quote-choice" x-on:click="page === 'quantity' ? back() : selectRate(rate)" x-bind:disabled="selecting"
                            x-bind:aria-pressed="page === 'quantity' && $wire.surfaceForm.production_rate_id == rate.id">
                            <span><span x-text="rate.name"></span><span class="block" x-bind:class="{ 'text-(--quote-muted)': page !== 'quantity' }" x-text="rate.value"></span></span>
                        </button>
                    </template>
                </div>
                <p x-show="!rates.length">{{ __('No matching rates.') }}</p>
                <div class="mt-12" x-show="group">
                    <h3 class="mb-2">{{ __('Substrate Category') }}</h3>
                    <button type="button" class="quote-choice w-full font-normal! sm:w-1/2" aria-pressed="true" x-text="group?.name" x-on:click="back()"></button>
                </div>
            </div>
        </div>
        <div class="quote-footer">
            <button type="button" class="px-3 py-2" x-on:click="back()" data-test="surface-picker-back">{{ __('Back') }}</button>
            <button type="button" x-show="page === 'quantity'" x-ref="done" x-cloak x-bind:disabled="selecting"
                wire:click="stageRoomSurface" wire:loading.attr="disabled" class="substrate-confirm" data-test="rate-done">{{ __('Done') }}</button>
        </div>
    </div>

    @include('partials.estimate-product-picker', ['target' => 'surface'])

    <form wire:key="substrate-details-{{ $stagingSurface ? 'staged' : 'standalone' }}" wire:submit="{{ $stagingSurface ? 'stageRoomSurface' : 'saveSurface' }}"
        x-show="page === 'details'" x-cloak class="substrate-details" data-test="surface-details">
        <header class="quote-heading flex items-center justify-between gap-3">
            <h2>{{ ($stagingSurface ? $roomIndex : $surfaceForm['id']) !== null ? __('Edit Substrate') : __('Add Substrate') }}</h2>
            <button type="button" class="text-base hover:underline" x-ref="changeRate" x-on:click="changeRate()" data-test="surface-change">{{ __('Change Selection') }}</button>
        </header>
        <div class="substrate-fields" x-on:scroll.throttle.60ms="
            const top = $el.getBoundingClientRect().top + 12
            const atEnd = $el.scrollTop > 0 && $el.scrollTop + $el.clientHeight >= $el.scrollHeight - 2
            currentSection = atEnd ? 'advanced' : ['advanced', 'notes', 'materials'].find(key => $refs[key]?.getBoundingClientRect().top <= top) || 'hours'
        ">
            @if ($rate = $this->chosenRate)
                @php
                    $preview = $this->surfacePreview;
                    $workRate = $preview?->input->rate ?? RateSnapshot::fromProductionRate($rate);
                    $counted = $workRate->measure === RateMeasure::Count;
                    $unitPrice = $workRate->calculation === RateCalculation::PricePerUnit;
                    $hourly = $workRate->hourlyRateCents ?? $this->estimate->hourly_rate_cents;
                    $coats = $workRate->coatsFor((int) ($surfaceForm['coats'] ?? 1));
                    $value = Decimal::plain($workRate->values[$coats - 1] ?? null);
                @endphp
                <section x-ref="hours" wire:key="work-fields-{{ $rate->id }}">
                    <h3>{{ __('Rate') }}</h3>
                    <div class="substrate-grid">
                        <label class="substrate-field col-span-2">
                            {{ __('Internal Label') }}
                            <input class="substrate-control" type="text" wire:model="surfaceForm.details.internal_label" placeholder="{{ $rate->name }}" data-test="surface-internal">
                            <flux:error name="surfaceForm.details.internal_label" />
                        </label>
                        <label class="substrate-field col-span-2">
                            {{ __('Client Label') }}
                            <input class="substrate-control" type="text" wire:model="surfaceForm.details.client_label" placeholder="{{ $rate->customer_label ?: __('Painting') }}" data-test="surface-client">
                            <flux:error name="surfaceForm.details.client_label" />
                        </label>
                    </div>
                    <div class="substrate-grid mt-[30px]">
                        <label class="substrate-field">
                            {{ $counted ? __('Quantity') : $workRate->measure->label().' ('.$workRate->measure->unit().')' }}
                            @if ($counted)
                                <input class="substrate-control" type="text" wire:model.live.debounce.300ms="surfaceForm.quantity" inputmode="decimal" data-test="surface-quantity">
                            @else
                                <output class="substrate-control">{{ $preview ? EstimateWorkOrder::quantity($preview->amount) : '—' }}</output>
                            @endif
                            <flux:error name="surfaceForm.quantity" />
                        </label>
                        @if ($workRate->usesCoats)
                            <label class="substrate-field">
                                {{ __('Coats') }}
                                <select class="substrate-control" wire:model.live="surfaceForm.coats" data-test="surface-coats">
                                    @foreach ($workRate->values as $index => $coatRate)
                                        @if ((float) $coatRate > 0 || $coats === $index + 1)
                                            <option value="{{ $index + 1 }}">{{ $index + 1 }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                <flux:error name="surfaceForm.coats" />
                            </label>
                        @endif
                    </div>
                    <div class="substrate-grid mt-[34px]">
                        <label class="substrate-field">
                            {{ __('Rate') }} ({{ $rateUnit($workRate) }})
                            <output class="substrate-control">{{ $value ?? '—' }}</output>
                        </label>
                        @unless ($unitPrice)
                            <label class="substrate-field">
                                {{ __('Prep (hr)') }}
                                <input class="substrate-control" type="text" wire:model.live.debounce.300ms="surfaceForm.prep_hours" inputmode="decimal" data-test="surface-prep">
                                <flux:error name="surfaceForm.prep_hours" />
                            </label>
                            <label class="substrate-field">
                                {{ __('Painting (hr)') }}
                                <output class="substrate-control">{{ $preview ? EstimateWorkOrder::quantity($preview->hours) : '—' }}</output>
                            </label>
                        @endunless
                    </div>
                    <div class="substrate-grid mt-[18px]">
                        <label class="substrate-field col-span-2">
                            {{ __('Calculated Price ($)') }}
                            <output class="substrate-control" data-test="surface-price">{{ $preview ? number_format($preview->workCents / 100, 2) : '—' }}</output>
                        </label>
                        <label class="substrate-check col-span-2">
                            <input type="checkbox" x-model="formula" data-test="surface-formula"> {{ __('Show Formula') }}
                        </label>
                    </div>
                    <div x-show="formula" x-cloak class="mt-6 text-center" data-test="surface-calculation">
                        @if (! $preview)
                            {{ __('Enter a valid quantity and hours to see the calculation.') }}
                        @elseif ($unitPrice)
                            {{ EstimateWorkOrder::quantity($preview->amount) }} × {{ '$'.$value }} = {{ Money::format($preview->totalCents(), true) }}
                        @else
                            <div class="substrate-formula">
                                <span>(</span>
                                @if ($workRate->calculation !== RateCalculation::FixedHours && (float) $value > 0)
                                    <div><b>{{ EstimateWorkOrder::quantity($preview->amount) }}</b>{{ __('Room') }}<br>({{ $counted ? __('items') : $workRate->measure->unit() }})</div>
                                    <span>{{ $counted || $workRate->calculation === RateCalculation::HoursPerUnit ? '×' : '÷' }}</span>
                                    <div><b>{{ $value }}</b>{{ __('Rate') }}<br>({{ $rateUnit($workRate) }})</div>
                                    <span title="{{ __('Rounded up to the next whole hour') }}">=</span>
                                @endif
                                <div><b>{{ $preview->hours }}</b>{{ __('Labor') }}<br>{{ __('(hr)') }}</div>
                                @if ($preview->prepHours)
                                    <span>+</span>
                                    <div><b>{{ $preview->prepHours }}</b>{{ __('Prep') }}<br>{{ __('(hr)') }}</div>
                                @endif
                                <span>)</span><span>×</span>
                                <div><b>{{ number_format($hourly / 100, 2) }}</b>{{ __('Hourly') }}<br>{{ __('($/hr)') }}</div>
                                <span>=</span>
                                <div><b>{{ number_format($preview->workCents / 100, 2) }}</b></div>
                            </div>
                            @if ($preview->materialsCents)
                                <p class="mt-2 text-xs text-slate-600">{{ __('With products') }} {{ Money::format($preview->workCents, true) }} + {{ Money::format($preview->materialsCents, true) }} = {{ Money::format($preview->totalCents(), true) }}</p>
                            @endif
                        @endif
                    </div>
                    <flux:error name="surfaceForm.production_rate_id" />
                    <flux:error name="surfaceForm.scope_status" />
                    <flux:error name="surfaceForm.details" />
                </section>

                <section x-ref="materials">
                    <h3>{{ __('Products') }}</h3>
                    @if ($unitPrice)
                        <p>{{ __('This rate is priced per unit and does not use paint.') }}</p>
                    @else
                        <div wire:sort="moveSurfaceProduct" class="divide-y divide-slate-200">
                            @foreach ($this->surfaceProducts as $index => $row)
                                @php
                                    $productPrice = $preview?->products[$index] ?? null;
                                    $paint = $productPrice['paint'] ?? null;
                                    $productField = $index ? 'surfaceForm.additional_products.'.($index - 1).'.paint_product_id' : 'surfaceForm.paint_product_id';
                                    $colorField = $index ? 'surfaceForm.additional_products.'.($index - 1).'.color' : 'surfaceForm.details.color';
                                    $linear = $workRate->measure === RateMeasure::LinearFeet;
                                    $coverage = $counted ? $paint?->coverageEach : ($linear ? $paint?->coverageLength : $paint?->coverageArea);
                                    $coverageUnit = $counted ? 'gal/item' : $workRate->measure->unit().'/gal';
                                @endphp
                                <div class="substrate-product" wire:key="surface-paint-{{ $index }}-{{ $row['paint_product_id'] }}" wire:sort:item="{{ $index }}"
                                    x-data="{ productFormula: false, editing: false }" data-test="surface-product-{{ $index }}">
                                    @if (count($this->surfaceProducts) > 1)
                                        <div data-product-move class="flex items-center gap-1 max-md:col-span-full md:flex-col">
                                            <span wire:sort:handle class="grid cursor-grab grid-cols-2 gap-[3px] p-2" title="{{ __('Drag to reorder') }}">
                                                @for ($dot = 0; $dot < 8; $dot++)
                                                    <span class="size-[3px] rounded-full bg-slate-400"></span>
                                                @endfor
                                            </span>
                                            @if (! $loop->first)
                                                <button type="button" class="rounded p-2 hover:bg-slate-100 md:p-1" aria-label="{{ __('Move product up') }}" wire:click="moveSurfaceProduct({{ $index }}, {{ $index - 1 }})">
                                                    <flux:icon.chevron-up variant="micro" />
                                                </button>
                                            @endif
                                            @if (! $loop->last)
                                                <button type="button" class="rounded p-2 hover:bg-slate-100 md:p-1" aria-label="{{ __('Move product down') }}" wire:click="moveSurfaceProduct({{ $index }}, {{ $index + 1 }})">
                                                    <flux:icon.chevron-down variant="micro" />
                                                </button>
                                            @endif
                                        </div>
                                    @endif
                                    <div class="min-w-0 md:col-start-2">
                                        <div class="grid gap-6 md:grid-cols-[3fr_2fr]">
                                            <label data-product-name class="substrate-field">
                                                {{ __('Name') }}
                                                <span class="mt-1 block text-base font-normal" x-show="!editing && $wire.surfaceForm.additional_products?.length">{{ $paint?->name }}</span>
                                                <select x-show="editing || !$wire.surfaceForm.additional_products?.length" class="substrate-control" wire:model.live="{{ $productField }}" data-test="{{ $index ? 'surface-paint-'.$index : 'surface-paint' }}" x-ref="product">
                                                    <option value="" @disabled(count($this->surfaceProducts) > 1)>{{ count($this->surfaceProducts) > 1 ? __('Select product') : __('No paint') }}</option>
                                                    @if ($paint && ! $this->paints->contains('id', $row['paint_product_id']))
                                                        <option value="{{ $row['paint_product_id'] }}">{{ $paint->name }}</option>
                                                    @endif
                                                    @foreach ($this->paints as $product)
                                                        <option value="{{ $product->id }}">{{ $paint && $product->id === (int) $row['paint_product_id'] ? $paint->name : $product->name }}</option>
                                                    @endforeach
                                                </select>
                                                <flux:error :name="$productField" />
                                            </label>
                                            <label class="substrate-field">
                                                {{ __('Color') }}
                                                <span class="mt-1 block text-base font-normal" x-show="!editing && $wire.surfaceForm.additional_products?.length" x-text="$wire.$get('{{ $colorField }}') || '- None -'"></span>
                                                <input x-show="editing || !$wire.surfaceForm.additional_products?.length" class="substrate-control" type="text" wire:model="{{ $colorField }}" placeholder="{{ __('Color') }}" data-test="{{ $index ? 'surface-color-'.$index : 'surface-color' }}" @disabled(! $row['paint_product_id'])>
                                                <flux:error :name="$colorField" />
                                            </label>
                                        </div>
                                        <div class="substrate-grid mt-[14px] lg:w-4/5">
                                            @foreach ([
                                                __('Coverage').' ('.$coverageUnit.')' => Decimal::plain($coverage),
                                                __('Volume (gal)') => $paint ? EstimateWorkOrder::quantity($productPrice['gallons']) : null,
                                                __('Unit Price ($/gal)') => $paint ? number_format($paint->priceCents / 100, 2) : null,
                                                __('Total Price ($)') => $paint ? number_format($productPrice['cents'] / 100, 2) : null,
                                            ] as $label => $amount)
                                                <label class="substrate-field">
                                                    {{ $label }}
                                                    <output x-bind:class="!editing && $wire.surfaceForm.additional_products?.length ? 'mt-1 block text-base font-normal' : 'substrate-control'">{{ $amount ?? '—' }}</output>
                                                </label>
                                            @endforeach
                                        </div>
                                        <label class="substrate-check mt-[10px]">
                                            <input type="checkbox" x-model="productFormula"> {{ __('Show Formula') }}
                                        </label>
                                        <div x-show="productFormula" x-cloak class="mt-2 rounded bg-(--quote-backdrop) p-3">
                                            @if ($paint && (float) $coverage > 0)
                                                {{ EstimateWorkOrder::quantity($preview->amount) }}
                                                {{ $counted ? '×' : '× '.$coats.' ÷' }} {{ Decimal::plain($coverage) }} ≈ {{ EstimateWorkOrder::quantity($productPrice['gallons']) }} {{ __('gal') }}<br>
                                                {{ EstimateWorkOrder::quantity($productPrice['gallons']) }} × {{ Money::format($paint->priceCents, true) }} {{ __('rounded up to') }} {{ Money::format($productPrice['cents'], true) }}
                                            @else
                                                {{ __('A valid quantity and a product with coverage are needed to calculate materials.') }}
                                            @endif
                                        </div>
                                    </div>
                                    <div class="flex flex-col items-center gap-5 border-s border-slate-200 pt-3">
                                        <button type="button" title="{{ __('Remove product') }}" aria-label="{{ __('Remove product') }}" wire:click="removeSurfaceProduct({{ $index }})" @disabled(! $row['paint_product_id'] && count($this->surfaceProducts) === 1) class="disabled:opacity-30">
                                            <flux:icon.minus-circle variant="solid" />
                                        </button>
                                        <button type="button" data-product-change title="{{ __('Change product') }}" aria-label="{{ __('Change product') }}" x-on:click="browseProducts({{ $index }})" data-test="surface-product-change-{{ $index }}">
                                            <flux:icon.arrows-right-left variant="mini" />
                                        </button>
                                        @if (count($this->surfaceProducts) > 1)
                                            <button type="button" class="mt-auto rounded bg-(--quote-pale) px-2 py-1 text-xs" data-product-edit
                                                x-on:click="editing = !editing" x-text="editing ? @js(__('Done')) : @js(__('Edit'))"></button>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <button type="button" class="quote-add" wire:loading.attr="disabled" data-product-add data-test="surface-add-product"
                            x-on:click="browseProducts()">
                            {{ __('+ Add Product') }}
                        </button>
                    @endif
                </section>

                <section x-ref="notes">
                    <h3>{{ __('Notes') }}</h3>
                    @if (filled($rate->notes))
                        <div class="substrate-note">
                            <h4>{{ __('Rate Notes') }}</h4>
                            <div class="estimate-prose">{{ $rate->notes }}</div>
                        </div>
                    @endif
                    @foreach ([
                        'area_description' => [__('Area View Description'), __('Describe this work when it is grouped by area.')],
                        'substrate_description' => [__('Substrate View Description'), __('Describe this work when it is grouped by substrate or offered separately.')],
                        'crew_note' => [__('Crew Note'), __('Only your team can see this note on the work order.')],
                    ] as $field => [$label, $help])
                        <div wire:key="surface-notes-{{ $field }}" class="not-last:mb-4 not-last:border-b not-last:border-slate-200 not-last:pb-4">
                            <div class="mb-1.5 flex items-center gap-1 text-xs font-medium">
                                {{ $label }}
                                <flux:tooltip :content="$help">
                                    <button type="button" class="text-(--quote-blue)" aria-label="{{ $help }}">
                                        <flux:icon.question-mark-circle variant="micro" />
                                    </button>
                                </flux:tooltip>
                            </div>
                            <x-estimate-rich-text wire:model="surfaceForm.details.{{ $field }}" :label="$label" :hide-label="true" />
                        </div>
                    @endforeach
                </section>

                <section x-ref="advanced" class="pb-9!">
                    <h3>{{ __('Advanced Options') }}</h3>
                    @foreach ([
                        'hide_from_customer' => [__('Hide From Customer'), __('Hide this substrate’s details. Its price still counts toward the area or option.')],
                        'hide_quantity_from_customer' => [__('Hide Quantity From Customer'), __('Omit the measured amount or item count on the customer estimate.')],
                        'hide_quantity_from_crew' => [__('Hide Quantity From Crew'), __('Omit the measured amount or item count on the work order.')],
                        'show_product' => [__('Show Product'), __('Include product names on the customer estimate.')],
                        'show_coats' => [__('Show Coats'), __('Include the coat count on the customer estimate when this rate uses coats.')],
                        'show_prep_hours' => [__('Show Prep Hours'), __('Include preparation time on the customer estimate.')],
                        'show_price' => [__('Show Price'), __('Show this substrate’s price before discounts and tax.')],
                    ] as $key => [$label, $help])
                        <div class="flex items-center gap-2" wire:key="substrate-setting-{{ $key }}">
                            <label class="substrate-check">
                                <input type="checkbox" wire:model="surfaceForm.visibility.{{ $key }}" data-test="surface-{{ $key }}"
                                    @if (! in_array($key, ['hide_from_customer', 'hide_quantity_from_crew'], true))
                                        x-bind:disabled="$wire.surfaceForm.visibility?.hide_from_customer"
                                    @endif>
                                {{ $label }}
                            </label>
                            <flux:tooltip :content="$help">
                                <button type="button" class="text-(--quote-blue)" aria-label="{{ $help }}">
                                    <flux:icon.question-mark-circle variant="micro" />
                                </button>
                            </flux:tooltip>
                        </div>
                    @endforeach
                    @unless ($unitPrice)
                        <div class="flex items-center gap-2">
                            <label class="substrate-check">
                                <input type="checkbox" wire:model.live="surfaceForm.use_custom_hourly_rate" @disabled(! $this->rateEditable) data-test="surface-override">
                                {{ __('Use Custom Hourly Rate') }}
                            </label>
                            <flux:tooltip :content="__('Only a manager can change the hourly rate for this substrate.')">
                                <button type="button" class="text-(--quote-blue)" aria-label="{{ __('About custom hourly rates') }}">
                                    <flux:icon.question-mark-circle variant="micro" />
                                </button>
                            </flux:tooltip>
                        </div>
                        <label class="substrate-field mt-3 max-w-72" x-show="$wire.surfaceForm.use_custom_hourly_rate" x-cloak>
                            {{ __('Hourly Rate ($/hr)') }}
                            <input class="substrate-control" type="text" inputmode="decimal" wire:model.live.debounce.300ms="surfaceForm.custom_hourly_rate"
                                @disabled(! $this->rateEditable) placeholder="{{ number_format($hourly / 100, 2, '.', '') }}" data-test="surface-hourly">
                            <flux:error name="surfaceForm.custom_hourly_rate" />
                        </label>
                    @endunless
                </section>
            @else
                <flux:error name="surfaceForm.production_rate_id" />
            @endif

            @if (! $stagingSurface && $surfaceForm['id'] === null && $otherAreas->isNotEmpty())
                <div class="flex flex-col gap-3 rounded-lg bg-slate-50 p-3 dark:bg-zinc-900" data-test="surface-also">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <flux:label>{{ __('Add it to other rooms too') }}</flux:label>
                        <div class="flex gap-1">
                            <flux:button type="button" size="xs" wire:click="alsoEveryArea" data-test="surface-also-all">{{ __('All rooms') }}</flux:button>
                            <flux:button type="button" size="xs" variant="ghost" wire:click="$set('surfaceForm.also_area_ids', [])" data-test="surface-also-none">{{ __('None') }}</flux:button>
                        </div>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        @foreach ($otherAreas as $other)
                            <flux:checkbox wire:model="surfaceForm.also_area_ids" :value="(string) $other->id" :label="$other->name" wire:key="also-area-{{ $other->id }}" />
                        @endforeach
                    </div>
                    <flux:text size="sm">{{ __('Each room is measured separately. Rooms that already have this work are skipped.') }}</flux:text>
                </div>
            @endif
        </div>
        @if ($this->chosenRate)
            <nav class="substrate-navigation" aria-label="{{ __('Substrate sections') }}">
                @foreach (['hours' => ['calculator', __('Hours/Cost')], 'materials' => ['shopping-cart', __('Materials')], 'notes' => ['document-text', __('Notes')], 'advanced' => ['cog-6-tooth', __('Advanced')]] as $section => [$icon, $label])
                    <button type="button" data-test="surface-{{ $section }}" x-bind:aria-current="currentSection === '{{ $section }}' ? 'location' : null"
                        x-on:click="$refs.{{ $section }}.scrollIntoView({ block: 'start' }); currentSection = '{{ $section }}'">
                        <flux:icon :name="$icon" variant="micro" /> {{ $label }}
                    </button>
                @endforeach
            </nav>
        @endif
        <div class="quote-footer">
            @if (($stagingSurface ? $roomIndex : $surfaceForm['id']) !== null)
                <flux:modal.close><button type="button" data-test="surface-back">{{ __('Back') }}</button></flux:modal.close>
            @else
                <button type="button" data-test="surface-back" x-on:click="changing = false; browse(groups.find(g => g.id == $wire.surfaceForm.category_id))">{{ __('Back') }}</button>
            @endif
            @if ($errors->has('surfaceForm.*'))
                <div role="alert" class="min-w-0 text-sm text-red-700">{{ $errors->first('surfaceForm.*') }}</div>
            @endif
            <button type="submit" class="substrate-confirm" wire:loading.attr="disabled" @disabled(! $this->chosenRate) data-test="save-surface">{{ __('Confirm') }}</button>
        </div>
    </form>
</flux:modal>
