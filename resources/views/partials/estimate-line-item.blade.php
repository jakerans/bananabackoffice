<flux:modal name="estimate-line-item" class="quote-dialog quote-line"
    x-data="{
        choosing: null, query: '', cost: false, notes: false, materials: false, showCosts: false, workHours: false,
        step: 'details', productSearch: '', productIndex: null, selecting: false,
        get page() { return this.step },
        get showPicker() { return this.choosing ?? !($wire.lineItemForm.id || $wire.lineItemForm.line_item_template_id) },
        browseProducts(index = null) {
            this.productIndex = index
            this.productSearch = ''
            this.step = 'products'
            const dialog = this.$el.closest('[data-flux-modal]').querySelector('dialog')
            this.$nextTick(() => requestAnimationFrame(() => {
                if (this.step === 'products' && dialog.open) dialog.querySelector('[data-test=line-product-search]').focus()
            }))
        },
        async pickProduct(id) {
            if (this.selecting) return
            this.selecting = true
            try {
                await this.$wire.chooseLineMaterial(id, this.productIndex)
                this.finishPicking()
            } finally {
                this.selecting = false
            }
        },
        finishPicking() {
            this.step = 'details'
            this.materials = true
            this.$nextTick(() => requestAnimationFrame(() => {
                const quantities = this.$refs.lineMaterials.querySelectorAll('[data-material-quantity]')
                const field = quantities[this.productIndex ?? quantities.length - 1]
                field?.focus()
                field?.select()
                field?.scrollIntoView({block: 'nearest'})
            }))
        },
        amount(units, price) {
            units = String(units ?? '').trim()
            price = String(price ?? '').trim()
            if (!/^(?:\d{1,6}(?:\.\d{1,2})?|\.\d{1,2})$/.test(units)
                || !/^\$?(?:\d{1,9}|[1-9]\d{0,2}(?:,\d{3}){1,2})(?:\.\d{1,2})?$/.test(price)) return null
            const dollars = Number(price.replace(/[$,]/g, ''))
            if (dollars > 10000000) return null
            return Math.round(Number(units) * 100) * Math.round(dollars * 100)
        },
        formatted(amount) {
            if (amount === null) return ''
            return Math.ceil(amount / 10000).toLocaleString('en-US', { minimumFractionDigits: 2 })
        },
        costBreakdown(rows) {
            if (!rows?.length) return ''
            const costs = rows.map(row => this.amount(row.quantity, row.unit_price))
            if (costs.includes(null)) return ''
            const money = value => (value / 10000).toLocaleString('en-US', {
                style: 'currency', currency: 'USD', maximumFractionDigits: 4
            })
            return costs.map(money).join(' + ') + (costs.length > 1 ? ' = ' + money(costs.reduce((a,b) => a+b)) : '')
        },
        linePrice(item, defaultRate, total = false) {
            const hourly = item.pricing === 'hours'
            const fixed = item.pricing === 'price'
            const units = fixed ? '1' : hourly ? item.hours : item.quantity
            const rate = fixed ? item.price : hourly ? item.hourly_rate?.trim() || defaultRate : item.price_each
            let amount = this.amount(units, rate)
            if (hourly && this.amount('1', rate) === 0) return ''
            if (!total) return this.formatted(amount)
            if (amount === null && (!item.materials?.length || (fixed ? rate : units))) return ''
            for (const row of item.materials ?? []) {
                const material = this.amount(row.quantity, row.unit_price)
                if (material === null) return ''
                amount = (amount ?? 0) + material
            }
            return '$' + this.formatted(amount)
        }
    }"
    x-on:line-product-created.window="finishPicking()"
    x-on:close="choosing = null; query = ''; step = 'details'; cost = notes = materials = showCosts = workHours = false; if ($wire.lineContext) $wire.cancelLineItem()">
    @include('partials.estimate-product-picker', ['target' => 'line'])
    @include('partials.estimate-template-picker', [
        'heading' => __('Create Line Item'),
        'templates' => $this->lineItemTemplates,
        'custom' => __('Custom Item'),
        'binding' => 'lineItemForm.line_item_template_id',
        'test' => 'line-item-template',
    ])

    <form wire:submit="saveLineItem" x-bind:hidden="showPicker || step !== 'details'" x-bind:class="{ 'quote-wide': !showPicker && step === 'details' }" x-cloak
        x-effect="if (!showPicker && step === 'details' && !notes && !cost && !materials) $nextTick(() => $refs.lineName.focus()); else if (showPicker) cost = notes = materials = false"
        data-test="line-item-details">
        <h2 data-line-edit="{{ ($lineContext['item'] ?? null) ? 'true' : 'false' }}" class="quote-heading flex min-h-[73px]! flex-wrap items-center justify-between gap-2 md:max-xl:items-start">
            {{ $lineItemForm['id'] === null ? __('Add Line Item') : __('Edit Line Item') }}
            <span class="text-end text-lg" x-show="cost || $wire.lineItemForm.materials?.length" x-cloak>
                <span class="block" data-test="line-item-price-preview"
                    x-text="linePrice($wire.lineItemForm, '{{ $this->estimate->hourly_rate_cents / 100 }}', true)"></span>
                <small class="font-normal" x-show="$wire.lineItemForm.pricing !== 'quantity' && ($wire.lineItemForm.pricing === 'hours' ? $wire.lineItemForm.hours : $wire.lineItemForm.work_order_hours)"
                    x-text="($wire.lineItemForm.pricing === 'hours' ? $wire.lineItemForm.hours : $wire.lineItemForm.work_order_hours) + ' hr'"></small>
            </span>
        </h2>
        <div class="quote-content" x-ref="lineBody">
            @if ($lineContext['item'] ?? null)
                <span wire:key="opened-line-{{ $lineContext['item'] }}"
                    x-init="cost = true; materials = !!$wire.lineItemForm.materials?.length; notes = !!($wire.lineItemForm.crew_note || $wire.lineItemForm.client_note); workHours = showCosts = false;
                        $nextTick(() => requestAnimationFrame(() => { $refs.lineBody.scrollTop = 0; $refs.lineName.focus({ preventScroll: true }) }))"></span>
            @endif
            <label class="block text-xs font-medium">
                {{ __('Name') }}
                <input wire:model="lineItemForm.name" x-ref="lineName" maxlength="200" data-test="line-item-name"
                    class="mt-1 block h-[38px] w-full rounded border border-(--quote-border) px-2 text-base font-normal focus:outline-2 focus:outline-[#0969ed]" />
            </label>
            <flux:error name="lineItemForm.name" />
            <flux:error name="lineItemForm.line_item_template_id" />
            <x-estimate-rich-text wire:model="lineItemForm.description" :label="__('Description')" class="mt-4 [&_.estimate-prose]:min-h-[87px]!" />
            <div class="mt-3 mb-6 flex flex-wrap gap-x-6 gap-y-3 [&_[data-flux-label]]:text-base! [&_[data-flux-label]]:font-normal [&_[data-flux-checkbox-indicator]]:rounded-xs [&_ui-checkbox:not([data-checked])_[data-flux-checkbox-indicator]]:bg-[#c4ccd9]">
                <flux:checkbox wire:model="lineItemForm.hidden_on_work_order" :label="__('Hidden on Work Order')" data-test="line-item-hidden" />
                @if ($lineItemForm['is_closet'] ?? false)
                    <flux:checkbox wire:model="lineItemForm.is_closet" :label="__('This is a closet')" data-test="line-item-is-closet" />
                @else
                    <flux:dropdown align="end" class="ms-auto">
                        <button type="button" aria-label="{{ __('Line item settings') }}" class="px-2 text-slate-500"><flux:icon.ellipsis-horizontal /></button>
                        <flux:menu>
                            <flux:menu.checkbox wire:model.live="lineItemForm.is_closet">{{ __('This is a closet') }}</flux:menu.checkbox>
                        </flux:menu>
                    </flux:dropdown>
                @endif
            </div>

            <flux:error name="lineItemForm.attachment" />
            @if ($errors->hasAny(['lineItemForm.crew_note', 'lineItemForm.client_note']))
                <span x-init="notes = true"></span>
            @endif
            @if ($errors->hasAny(['lineItemForm.hours', 'lineItemForm.work_order_hours', 'lineItemForm.hourly_rate', 'lineItemForm.price', 'lineItemForm.pricing', 'lineItemForm.quantity', 'lineItemForm.hours_each', 'lineItemForm.price_each']))
                <span x-init="cost = true; workHours = true"></span>
            @endif
            <section id="line-item-cost" x-show="cost" x-cloak class="border-t border-slate-200 pt-4 pb-4">
                <fieldset>
                    <legend class="mb-2 text-sm font-medium">{{ __('Calculate Price By') }}</legend>
                    <div class="flex flex-wrap gap-x-4 gap-y-2">
                        @foreach (['hours' => 'Hourly Rate', 'quantity' => 'Quantity', 'price' => 'Custom'] as $mode => $label)
                            <label wire:key="line-mode-{{ $mode }}" class="flex cursor-pointer items-center gap-2.5 text-base">
                                <input type="radio" name="line-pricing" wire:model="lineItemForm.pricing" value="{{ $mode }}" class="size-5 accent-[#0969ed]" data-test="line-mode-{{ $mode }}">
                                {{ __($label) }}
                            </label>
                        @endforeach
                    </div>
                    <flux:error name="lineItemForm.pricing" />
                </fieldset>
                <div :class="{ 'custom-pricing': $wire.lineItemForm.pricing === 'price' }" class="line-cost-fields mt-6 grid gap-3 text-xs font-medium sm:grid-cols-[25%_10%_29%_10%_26%] sm:gap-0 [&_input]:mt-1.5 [&_input]:block [&_input]:h-[38px] [&_input]:w-full [&_input]:rounded [&_input]:border [&_input]:border-(--quote-border) [&_input]:px-2 [&_input]:text-base [&_input]:font-normal [&_input]:focus:outline-[#0969ed]">
                    <div x-show="$wire.lineItemForm.pricing === 'hours'">
                        <label>{{ __('Hours') }}<input wire:model="lineItemForm.hours" inputmode="decimal" data-test="line-item-hours"></label>
                        <flux:error name="lineItemForm.hours" />
                    </div>
                    <div x-show="$wire.lineItemForm.pricing === 'quantity'">
                        <label>{{ __('Quantity') }}<input wire:model="lineItemForm.quantity" inputmode="decimal" data-test="line-item-quantity"></label>
                        <flux:error name="lineItemForm.quantity" />
                    </div>
                    <div x-show="$wire.lineItemForm.pricing !== 'price'" aria-hidden="true" class="relative mt-[25px] hidden h-8 items-center justify-center text-sm before:absolute before:w-full before:border-t before:border-current sm:flex">
                        <span class="z-10 grid size-8 place-items-center rounded-full bg-slate-200">×</span>
                    </div>
                    <div x-show="$wire.lineItemForm.pricing === 'hours'">
                        <label>{{ __('Hourly Rate ($/HR)') }}
                            <input wire:model="lineItemForm.hourly_rate" inputmode="decimal" data-test="line-item-rate"
                                placeholder="{{ \App\Support\Pricing\Decimal::plain(number_format($this->estimate->hourly_rate_cents / 100, 2, '.', '')) }}"
                                class="placeholder:text-(--quote-ink) read-only:bg-slate-50" @readonly(! $this->rateEditable)>
                        </label>
                        <flux:error name="lineItemForm.hourly_rate" />
                    </div>
                    <div x-show="$wire.lineItemForm.pricing === 'quantity'">
                        <label>{{ __('Price Each ($)') }}<input wire:model="lineItemForm.price_each" inputmode="decimal" data-test="line-item-price-each"></label>
                        <flux:error name="lineItemForm.price_each" />
                    </div>
                    <div x-show="$wire.lineItemForm.pricing !== 'price'" aria-hidden="true" class="relative mt-[25px] hidden h-8 items-center justify-center text-sm before:absolute before:w-full before:border-t before:border-current sm:flex">
                        <span class="z-10 grid size-8 place-items-center rounded-full bg-slate-200">=</span>
                    </div>
                    <label x-show="$wire.lineItemForm.pricing !== 'price'">{{ __('Price ($)') }}
                        <output class="mt-1.5 block min-h-[38px] rounded border border-(--quote-border) bg-[#e8ebef] px-2 py-1.5 text-base font-normal tabular-nums wrap-anywhere"
                            title="{{ __('Line item prices round up to the next whole dollar.') }}" data-test="line-item-total"
                            x-text="linePrice($wire.lineItemForm, '{{ $this->estimate->hourly_rate_cents / 100 }}')"></output>
                    </label>
                    <div x-show="$wire.lineItemForm.pricing === 'quantity'" class="sm:mt-3">
                        <label>{{ __('Hours Each') }}<input wire:model="lineItemForm.hours_each" inputmode="decimal" data-test="line-item-hours-each"></label>
                        <flux:error name="lineItemForm.hours_each" />
                    </div>
                    <div x-show="$wire.lineItemForm.pricing === 'price'">
                        <label>{{ __('Price ($)') }}<input wire:model="lineItemForm.price" inputmode="decimal" data-test="line-item-price"></label>
                        <flux:error name="lineItemForm.price" />
                    </div>
                    <div x-show="$wire.lineItemForm.pricing === 'price'" class="sm:col-start-3">
                        <button type="button" class="mt-5 inline-flex h-10 items-center gap-1 rounded hover:bg-slate-200 px-2 text-base text-slate-600"
                            x-show="!workHours && !$wire.lineItemForm.work_order_hours" data-test="add-work-hours"
                            x-on:click="workHours = true; $nextTick(() => requestAnimationFrame(() => $refs.workHours.focus()))">
                            <flux:icon.plus variant="micro" /> {{ __('Hrs for Work Order') }}
                        </button>
                        <label x-show="workHours || $wire.lineItemForm.work_order_hours">{{ __('Hrs for Work Order') }}
                            <input wire:model="lineItemForm.work_order_hours" x-ref="workHours" inputmode="decimal" data-test="line-work-hours">
                        </label>
                        <flux:error name="lineItemForm.work_order_hours" />
                    </div>
                </div>
            </section>
            <section id="line-item-notes" x-show="notes" x-cloak class="grid gap-8 border-t border-slate-200 py-4 [&_.estimate-prose]:min-h-[87px]!">
                <x-estimate-rich-text wire:model="lineItemForm.crew_note" :label="__('Crew Note')" />
                <x-estimate-rich-text wire:model="lineItemForm.client_note" :label="__('Client Note')" />
            </section>
            @include('partials.estimate-line-materials')
            @if ($lineContext)
                @php
                    $line = $lineContext['item'] ? $this->option->lineItems->find($lineContext['item']) : null;
                    $lineFiles = $line && $line->scope_status !== 'archived'
                        ? \App\Support\Attachments\EstimateMedia::editor($this->option, $line)->get()->except(array_keys($lineMedia['removals'] ?? []))
                        : new \Illuminate\Database\Eloquent\Collection;
                @endphp
                @include('partials.estimate-media-gallery', ['files' => $lineFiles, 'draftLabels' => $lineMedia['labels'] ?? []])
                @if ($lineMedia)
                    @foreach ($lineMedia['uploads'] as $upload)
                        @php($caption = $lineMedia['labels'][\App\Support\Attachments\EstimateMedia::uploadKey($upload)] ?? [])
                        <div class="mt-2 flex items-center gap-2 text-sm wrap-anywhere">
                            <flux:icon.paper-clip variant="mini" />
                            <span>{{ filled($caption['title'] ?? null) ? $caption['title'] : $upload->getClientOriginalName() }}<span class="block whitespace-pre-line">{{ $caption['description'] ?? '' }}</span></span>
                        </div>
                    @endforeach
                    <p class="mt-2 text-center text-xs text-slate-500">{{ __('Choose :action to keep file changes. Closing this line item discards them.', ['action' => $lineContext['item'] ? __('Done') : __('Confirm')]) }}</p>
                @endif
            @endif
        </div>
        <div class="grid min-h-14 grid-cols-4 items-center justify-items-center gap-1 border-t border-slate-200 px-2 sm:px-7">
            @foreach (['cost' => ['calculator', __('Hours/Cost')], 'notes' => ['document-text', __('Notes')], 'materials' => ['shopping-cart', __('Materials')]] as $key => [$icon, $label])
                <button type="button" data-test="line-item-{{ $key }}" title="{{ $label }}"
                    x-on:click="{{ $key }} = !{{ $key }}; if ({{ $key }}) $nextTick(() => requestAnimationFrame(() => {
                        const panel = document.getElementById('line-item-{{ $key }}')
                        const selector = '{{ $key }}' === 'notes' ? '[contenteditable]' : 'input:not([type=radio]):not([type=color]), button[data-product-add]'
                        Array.from(panel.querySelectorAll(selector)).find(field => field.offsetHeight && !field.disabled)?.focus()
                        panel.scrollIntoView({block: 'nearest'})
                    }))"
                    x-bind:aria-expanded="{{ $key }}" aria-controls="line-item-{{ $key }}"
                    class="inline-flex min-h-10 items-center gap-2 rounded px-2 text-sm max-sm:flex-col max-sm:gap-1 max-sm:px-0 max-sm:text-xs font-medium text-[#546378] hover:bg-slate-100 aria-expanded:bg-[#f7f8fa] sm:px-3 sm:text-base">
                    <flux:icon :name="$icon" variant="micro" /> <span class="md:max-xl:sr-only">{{ $label }}</span>
                </button>
            @endforeach
            <button type="button" data-test="line-item-media" wire:click="openLineMedia" title="{{ __('Media') }}"
                class="inline-flex min-h-10 items-center gap-2 rounded px-2 text-sm max-sm:flex-col max-sm:gap-1 max-sm:px-0 max-sm:text-xs font-medium text-[#546378] hover:bg-slate-100 sm:px-3 sm:text-base">
                <flux:icon.camera variant="micro" /> <span class="md:max-xl:sr-only">{{ __('Media') }}</span>
            </button>
        </div>
        <div class="quote-footer">
            @if ($lineContext['item'] ?? null)
                @include('partials.estimate-item-navigation', ['line' => true])
            @else
                <span></span>
            @endif
            <flux:button type="submit" variant="primary" class="min-h-[42px]! px-4! rounded! text-base!" data-test="save-line-item">{{ ($lineContext['item'] ?? null) ? __('Done') : __('Confirm') }}</flux:button>
        </div>
    </form>
</flux:modal>
