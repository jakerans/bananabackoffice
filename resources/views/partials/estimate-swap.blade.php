@if ($this->editable)
    <flux:button type="button" size="sm" variant="ghost" icon="arrows-right-left" wire:click="openProductSwap"
        :disabled="\App\Actions\Estimates\SwapEstimateProducts::sources($this->option) === []"
        data-test="swap-products">{{ __('Swap Products') }}</flux:button>

    <x-confirmation-modal :estimate-dialog="true"
        name="estimate-swap"
        :title="__('Swap Products')"
        :description="__('Replace one product across this estimate, including options. Archived work stays unchanged.')"
        action="swapProducts"
        :confirm-label="__('Confirm')"
        confirm-variant="primary"
        confirm-test="confirm-product-swap"
        error="productSwap"
        x-on:close="if ($wire.swapReview) $wire.closeProductSwap()"
    >
        @if ($swapReview !== null && $swapSource !== null)
            <flux:select :label="__('From Product')" wire:change="chooseSwapSource($event.target.value)" data-test="swap-source">
                @foreach ($swapReview['sources'] as $id => $product)
                    <option value="{{ $id }}" @selected($id === $swapSource)>{{ $product['name'] }}</option>
                @endforeach
            </flux:select>

            <div wire:key="swap-target-{{ $swapSource }}" class="space-y-4">
                <flux:select :label="__('To Product')" wire:model="swapReplacement" data-test="swap-replacement">
                    <option value="">{{ __('Select a product') }}</option>
                    @foreach ($swapReview['products'] as $id => $product)
                        @if ($id !== $swapSource)
                            <option value="{{ $id }}">{{ $product['label'] }}</option>
                        @endif
                    @endforeach
                </flux:select>
                <flux:error name="swapReplacement" />

                @php($rows = $swapReview['sources'][$swapSource]['rows'])
                <div class="space-y-2">
                    <flux:heading>{{ trans_choice(':count surface will change|:count surfaces will change', count($rows)) }}</flux:heading>
                    <ul class="max-h-48 divide-y divide-slate-200 overflow-y-auto rounded-lg border border-slate-200 bg-slate-50 px-3 text-sm">
                        @foreach ($rows as $id => $label)
                            <li class="py-2" wire:key="swap-surface-{{ $id }}">{{ $label }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
    </x-confirmation-modal>
@endif
