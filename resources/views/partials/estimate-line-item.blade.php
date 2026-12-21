@use('App\Support\Money')

<flux:modal name="estimate-line-item" class="quote-dialog" x-bind:class="{ 'quote-wide': !showPicker }"
    x-data="{
        choosing: null,
        query: '',
        get showPicker() { return this.choosing ?? !($wire.lineItemForm.id || $wire.lineItemForm.line_item_template_id) }
    }"
    x-on:close="choosing = null; query = ''">
    @include('partials.estimate-template-picker', [
        'heading' => $addingOption ? __('Create Line Item Option') : __('Create Line Item'),
        'templates' => $this->lineItemTemplates,
        'custom' => __('Custom Item'),
        'binding' => 'lineItemForm.line_item_template_id',
        'test' => 'line-item-template',
    ])

    <form wire:submit="saveLineItem" x-show="!showPicker" x-cloak class="quote-content flex flex-col gap-4">
        <flux:heading size="lg">{{ $lineItemForm['id'] === null ? __('Add Line Item') : __('Edit Line Item') }}</flux:heading>
        <flux:input wire:model="lineItemForm.name" :label="__('Name')" data-test="line-item-name" />
        <flux:error name="lineItemForm.line_item_template_id" />
        <flux:textarea wire:model="lineItemForm.description" :label="__('Description')" rows="3" />

        <details open class="group rounded-lg border border-slate-200 dark:border-zinc-700">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-2 p-3 text-sm font-semibold">
                {{ __('Hours/Cost') }}
                <flux:icon.chevron-down variant="mini" class="group-open:rotate-180" />
            </summary>
            <div class="space-y-4 border-t border-slate-200 p-3 dark:border-zinc-700">
                <flux:radio.group wire:model.live="lineItemForm.pricing" :label="__('Calculate Price By')" variant="segmented">
                    <flux:radio value="hours" :label="__('Hourly Rate')" />
                    <flux:radio value="quantity" :label="__('Quantity')" />
                    <flux:radio value="price" :label="__('Custom')" />
                </flux:radio.group>
                <div wire:key="line-item-pricing-{{ $lineItemForm['pricing'] }}" class="grid gap-3 sm:grid-flow-col sm:auto-cols-fr">
                    @if ($lineItemForm['pricing'] === 'hours')
                        <flux:input wire:model="lineItemForm.hours" :label="__('Hours')" inputmode="decimal" data-test="line-item-hours" />
                        <flux:input wire:model="lineItemForm.hourly_rate" :label="__('Hourly Rate ($)')" inputmode="decimal" :placeholder="Money::format($this->estimate->hourly_rate_cents)" :disabled="! $this->rateEditable" />
                    @elseif ($lineItemForm['pricing'] === 'price')
                        <flux:input wire:model="lineItemForm.price" :label="__('Price ($)')" inputmode="decimal" data-test="line-item-price" />
                    @else
                        <flux:input wire:model="lineItemForm.quantity" :label="__('Quantity')" inputmode="decimal" data-test="line-item-quantity" />
                        <flux:input wire:model="lineItemForm.hours_each" :label="__('Hours Each')" inputmode="decimal" />
                        <flux:input wire:model="lineItemForm.price_each" :label="__('Price Each ($)')" inputmode="decimal" data-test="line-item-price-each" />
                    @endif
                </div>
                <flux:text size="sm">{{ __('Line item prices round up to the next whole dollar.') }}</flux:text>
            </div>
        </details>
        @foreach (['hours' => ['hours', 'hourly_rate'], 'price' => ['price'], 'quantity' => ['quantity', 'hours_each', 'price_each']] as $mode => $fields)
            @if ($lineItemForm['pricing'] !== $mode)
                @foreach ($fields as $field)
                    <flux:error name="lineItemForm.{{ $field }}" />
                @endforeach
            @endif
        @endforeach
        <flux:checkbox wire:model="lineItemForm.is_closet" :label="__('This is a closet')" data-test="line-item-is-closet" />

        <div class="flex items-center justify-between gap-2 border-t border-slate-200 pt-4 dark:border-zinc-700">
            <flux:button type="button" variant="ghost" icon="chevron-left" x-on:click="choosing = true">{{ __('Back') }}</flux:button>
            <flux:button type="submit" variant="primary" data-test="save-line-item">{{ __('Confirm') }}</flux:button>
        </div>
    </form>
</flux:modal>
