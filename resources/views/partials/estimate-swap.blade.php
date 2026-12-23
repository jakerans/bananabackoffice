@if ($this->editable)
    <flux:button type="button" size="sm" variant="ghost" icon="arrows-right-left" wire:click="openProductSwap"
        :disabled="\App\Actions\Estimates\SwapEstimateProducts::sources($this->option) === []"
        data-test="swap-products">{{ __('Swap Products') }}</flux:button>

    <x-confirmation-modal :estimate-dialog="true"
        name="estimate-swap"
        :title="__('Swap Products')"
        :description="isset($swapReview['selection']) ? __('Swap products only on the selected work. Unselected items and options stay unchanged.') : __('Swap products across included work and options. Archived work stays unchanged.')"
        action="swapProducts"
        :confirm-label="__('Confirm')"
        confirm-variant="primary"
        :confirm-disabled="in_array(null, $swapSources, true) || in_array('', $swapReplacements, true)"
        confirm-test="confirm-product-swap"
        error="productSwap"
        x-on:close="if ($wire.swapReview) $wire.closeProductSwap()"
    >
        @if ($swapReview !== null)
            <div class="space-y-2">
                @foreach ($swapSources as $index => $sourceId)
                    <div wire:key="swap-row-{{ $index }}-{{ $sourceId }}" class="space-y-2">
                        <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)_1.75rem]">
                            <flux:select :label="__('From Product')" wire:change="chooseSwapSource({{ $index }}, $event.target.value)" data-test="swap-source"
                                :title="$swapReview['sources'][$sourceId]['name'] ?? __('Select a Product')">
                                <option value="">{{ __('Select a Product') }}</option>
                                @foreach ($swapReview['sources'] as $id => $product)
                                    <option value="{{ $id }}" @selected($id === $sourceId)
                                        @disabled($id !== $sourceId && in_array($id, $swapSources, true))>{{ $product['name'] }}</option>
                                @endforeach
                            </flux:select>
                            <flux:icon.arrow-right class="mb-3 hidden size-4 sm:block" />
                            <flux:select :label="__('To Product')" wire:model.live="swapReplacements.{{ $index }}" :disabled="$sourceId === null" data-test="swap-replacement">
                                <option value="">{{ __('Select a Product') }}</option>
                                @foreach ($swapReview['products'] as $id => $product)
                                    @if ($id !== $sourceId)
                                        <option value="{{ $id }}">{{ $product['label'] }}</option>
                                    @endif
                                @endforeach
                            </flux:select>
                            @if (count($swapSources) > 1)
                                <flux:button type="button" variant="ghost" icon="x-mark" :aria-label="__('Remove product swap :number', ['number' => $index + 1])"
                                    wire:click="removeProductSwap({{ $index }})" />
                            @elseif ($sourceId !== null)
                                <flux:button type="button" variant="ghost" icon="minus-circle" :aria-label="__('Clear product swap')"
                                    wire:click="chooseSwapSource({{ $index }}, '')" />
                            @endif
                        </div>
                        @if ($sourceId !== null)
                            <div class="swap-surfaces rounded-md bg-wall-teal/10 p-3 text-sm text-ink">
                                <button type="button" class="float-end flex min-h-8 items-center gap-1 rounded px-2 text-zinc-600 hover:bg-wall-teal/15"
                                    wire:click="chooseSwapSource({{ $index }}, '')" data-test="reset-product-swap">
                                    <flux:icon.arrow-uturn-left variant="micro" /> {{ __('Reset') }}
                                </button>
                                @foreach (['rows' => ':count surface will change|:count surfaces will change', 'items' => ':count line item will change|:count line items will change'] as $kind => $heading)
                                    @php($rows = $swapReview['sources'][$sourceId][$kind])
                                    @if ($rows)
                                        <flux:heading>{{ trans_choice($heading, count($rows)) }}</flux:heading>
                                        <ul class="max-h-32 overflow-y-auto" wire:key="swap-{{ $sourceId }}-{{ $kind }}">
                                            @foreach ($rows as $id => $label)
                                                <li wire:key="swap-{{ $sourceId }}-{{ $kind }}-{{ $id }}">{{ $label }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endforeach
                @if (count($swapReview['sources']) > 1)
                    <flux:button type="button" variant="ghost" size="sm" icon="plus" wire:click="addProductSwap"
                        :disabled="count($swapSources) >= count($swapReview['sources'])" data-test="add-product-swap">{{ __('Add product swap') }}</flux:button>
                @endif
            </div>
        @endif
    </x-confirmation-modal>
@endif
