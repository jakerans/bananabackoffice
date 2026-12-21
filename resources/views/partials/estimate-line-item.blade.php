<flux:modal name="estimate-line-item" class="quote-dialog"
    x-data="{
        choosing: null,
        query: '',
        cost: false, notes: false,
        get showPicker() { return this.choosing ?? !($wire.lineItemForm.id || $wire.lineItemForm.line_item_template_id) },
        linePrice(item, defaultRate, currency = false) {
            const hourly = item.pricing === 'hours'
            const fixed = item.pricing === 'price'
            const units = fixed ? '1' : (hourly ? item.hours : item.quantity)?.trim()
            const rate = fixed ? item.price?.trim() : hourly ? item.hourly_rate?.trim() || defaultRate : item.price_each?.trim()
            if (!/^(?:\d{1,6}(?:\.\d{1,2})?|\.\d{1,2})$/.test(units)
                || !/^\$?(?:\d{1,9}|[1-9]\d{0,2}(?:,\d{3}){1,2})(?:\.\d{1,2})?$/.test(rate)) return ''
            const dollars = Number(rate.replace(/[$,]/g, ''))
            if ((hourly && !dollars) || dollars > 10000000) return ''
            return (currency ? '$' : '') + Math.ceil(Number(units) * dollars).toLocaleString('en-US', { minimumFractionDigits: 2 })
        }
    }"
    x-on:close="choosing = null; query = ''; cost = notes = false; if ($wire.lineContext) $wire.cancelLineItem()">
    @include('partials.estimate-template-picker', [
        'heading' => __('Create Line Item'),
        'templates' => $this->lineItemTemplates,
        'custom' => __('Custom Item'),
        'binding' => 'lineItemForm.line_item_template_id',
        'test' => 'line-item-template',
    ])

    <form wire:submit="saveLineItem" x-bind:hidden="showPicker" x-bind:class="{ 'quote-wide': !showPicker }" x-cloak
        x-effect="if (!showPicker && !notes && !cost) $nextTick(() => $refs.lineName.focus()); else if (showPicker) cost = notes = false"
        data-test="line-item-details">
        <h2 class="quote-heading flex min-h-[73px]! flex-wrap items-center justify-between gap-2">
            {{ $lineItemForm['id'] === null ? __('Add Line Item') : __('Edit Line Item') }}
            <span class="text-end text-lg" x-show="cost" x-cloak>
                <span class="block" data-test="line-item-price-preview"
                    x-text="linePrice($wire.lineItemForm, '{{ $this->estimate->hourly_rate_cents / 100 }}', true)"></span>
                <small class="font-normal" x-show="$wire.lineItemForm.pricing === 'hours' && $wire.lineItemForm.hours"
                    x-text="$wire.lineItemForm.hours + ' hr'"></small>
            </span>
        </h2>
        <div class="quote-content">
            <label class="block text-xs font-medium">
                {{ __('Name') }}
                <input wire:model="lineItemForm.name" x-ref="lineName" maxlength="200" data-test="line-item-name"
                    class="mt-1 block h-[38px] w-full rounded border border-(--quote-border) px-2 text-base font-normal focus:outline-2 focus:outline-[#0969ed]" />
            </label>
            <flux:error name="lineItemForm.name" />
            <flux:error name="lineItemForm.line_item_template_id" />
            <x-estimate-rich-text wire:model="lineItemForm.description" :label="__('Description')" class="mt-4 [&_.estimate-prose]:min-h-[87px]!" />
            <div class="mt-3 mb-6 flex flex-wrap gap-x-6 gap-y-3">
                <flux:checkbox wire:model="lineItemForm.hidden_on_work_order" :label="__('Hidden on Work Order')" data-test="line-item-hidden" />
                <flux:checkbox wire:model="lineItemForm.is_closet" :label="__('This is a closet')" data-test="line-item-is-closet" />
            </div>

            <flux:error name="lineItemForm.attachment" />
            @if ($errors->hasAny(['lineItemForm.crew_note', 'lineItemForm.client_note']))
                <span x-init="notes = true"></span>
            @endif
            @if ($errors->hasAny(['lineItemForm.hours', 'lineItemForm.hourly_rate', 'lineItemForm.price', 'lineItemForm.pricing', 'lineItemForm.quantity', 'lineItemForm.hours_each', 'lineItemForm.price_each']))
                <span x-init="cost = true"></span>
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
                <div class="mt-6 grid gap-3 text-xs font-medium sm:grid-cols-[25%_10%_29%_10%_26%] sm:gap-0 [&_input]:mt-1.5 [&_input]:block [&_input]:h-[38px] [&_input]:w-full [&_input]:rounded [&_input]:border [&_input]:border-(--quote-border) [&_input]:px-2 [&_input]:text-base [&_input]:font-normal [&_input]:focus:outline-[#0969ed]">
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
                        <p class="mt-1 font-normal text-slate-500">{{ __('Line item prices round up to the next whole dollar.') }}</p>
                    </div>
                </div>
            </section>
            <section id="line-item-notes" x-show="notes" x-cloak class="grid gap-8 border-t border-slate-200 py-4 [&_.estimate-prose]:min-h-[87px]!"
                x-effect="if (notes) $nextTick(() => requestAnimationFrame(() => $el.querySelector('[contenteditable]').focus()))">
                <x-estimate-rich-text wire:model="lineItemForm.crew_note" :label="__('Crew Note')" />
                <x-estimate-rich-text wire:model="lineItemForm.client_note" :label="__('Client Note')" />
            </section>
            @if ($lineContext)
                @php
                    $line = $lineContext['item'] ? $this->option->lineItems->find($lineContext['item']) : null;
                    $lineFiles = $line && $line->scope_status !== 'archived'
                        ? \App\Support\Attachments\EstimateMedia::editor($this->option, $line)->get()->except(array_keys($lineMedia['removals'] ?? []))
                        : new \Illuminate\Database\Eloquent\Collection;
                @endphp
                @include('partials.estimate-media-gallery', ['files' => $lineFiles])
                @if ($lineMedia)
                    @foreach ($lineMedia['uploads'] as $upload)
                        <div class="mt-2 flex items-center gap-2 text-sm wrap-anywhere"><flux:icon.paper-clip variant="mini" />{{ $upload->getClientOriginalName() }}</div>
                    @endforeach
                    <p class="mt-2 text-center text-xs text-slate-500">{{ __('Choose Confirm to keep file changes. Closing this line item discards them.') }}</p>
                @endif
            @endif
        </div>
        <div class="flex min-h-14 flex-wrap items-center justify-around gap-1 border-t border-slate-200 px-2 sm:px-7">
            @foreach (['cost' => ['calculator', __('Hours/Cost')], 'notes' => ['document-text', __('Notes')]] as $key => [$icon, $label])
                <button type="button" data-test="line-item-{{ $key }}"
                    x-on:click="{{ $key }} = !{{ $key }}"
                    x-bind:aria-expanded="{{ $key }}" aria-controls="line-item-{{ $key }}"
                    class="inline-flex min-h-10 items-center gap-2 rounded px-2 text-sm font-medium text-[#546378] hover:bg-slate-100 aria-expanded:bg-[#f7f8fa] sm:px-3 sm:text-base">
                    <flux:icon :name="$icon" variant="micro" /> {{ $label }}
                </button>
            @endforeach
            <button type="button" data-test="line-item-media" wire:click="openLineMedia"
                class="inline-flex min-h-10 items-center gap-2 rounded px-2 text-sm font-medium text-[#546378] hover:bg-slate-100 sm:px-3 sm:text-base">
                <flux:icon.camera variant="micro" /> {{ __('Media') }}
            </button>
        </div>
        <div class="quote-footer">
            <flux:button type="button" variant="ghost" icon="chevron-left" x-on:click="choosing = true">{{ __('Back') }}</flux:button>
            <flux:button type="submit" variant="primary" class="min-h-[42px]! min-w-[94px]! rounded! text-base!" data-test="save-line-item">{{ __('Confirm') }}</flux:button>
        </div>
    </form>
</flux:modal>
