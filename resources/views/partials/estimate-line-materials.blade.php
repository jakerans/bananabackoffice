@if ($errors->hasAny(['lineItemForm.materials', 'lineItemForm.materials.*']))
    <span x-init="materials = true; $nextTick(() => $refs.lineMaterials.scrollIntoView({block: 'nearest'}))"></span>
@endif
<section id="line-item-materials" x-ref="lineMaterials" x-show="materials" x-cloak class="border-t border-slate-200 pt-5 pb-4">
    <flux:error name="lineItemForm.materials" />
    <table class="line-material-table w-full table-fixed text-left text-base" data-test="line-material-table">
        <caption class="sr-only">{{ __('Materials') }}</caption>
        <thead class="bg-(--quote-ink) text-white">
            <tr>
                <th scope="col">{{ __('Name') }}</th>
                <th scope="col" class="w-[15%]">{{ __('Qty/Vol') }}</th>
                <th scope="col" class="w-[15%]">{{ __('Unit Price') }}</th>
                <th scope="col" class="w-[15%]">
                    {{ __('Cost') }}
                    <button type="button" class="inline-flex align-middle" x-show="$wire.lineItemForm.materials?.length"
                        x-on:click="showCosts = !showCosts" x-bind:aria-expanded="showCosts"
                        aria-label="{{ __('Show unrounded material costs') }}" data-test="line-show-costs">
                        <flux:icon.information-circle variant="micro" />
                    </button>
                </th>
                <th scope="col" class="w-16"><span class="sr-only">{{ __('Actions') }}</span></th>
            </tr>
        </thead>
        <tbody>
            @if ($lineContext)
                @php
                    $savedMaterials = $lineContext['item'] ? $this->option->lineItems->find($lineContext['item'])?->materials : [];
                    $names = collect($savedMaterials)->pluck('name', 'paint_product_id');
                @endphp
                @foreach ((array) ($lineItemForm['materials'] ?? []) as $index => $row)
                    @continue(!is_int($index) || $index < 0 || !is_array($row))
                    @php
                        $productId = is_numeric($row['paint_product_id'] ?? null) ? (int) $row['paint_product_id'] : 0;
                        $name = $names->get($productId) ?? $this->paints->find($productId)?->name ?? __('Select Product');
                        $field = 'lineItemForm.materials.'.$index;
                    @endphp
                    <tr class="border-b border-slate-100" wire:key="line-material-{{ $index }}-{{ $productId }}">
                        <td>
                            <button type="button" data-product-change class="substrate-control truncate text-left hover:border-blue-500"
                                x-on:click="browseProducts({{ $index }})" data-test="line-material-product-{{ $index }}"
                                aria-label="{{ __('Change product :name', ['name' => $name]) }}">{{ $name }}</button>
                            <flux:error :name="$field" />
                            <flux:error :name="$field.'.paint_product_id'" />
                            @if (filled($row['color'] ?? null) || $errors->has($field.'.color'))
                                <label class="mt-1 block">{{ __('Color') }}
                                    <input type="text" class="substrate-control" wire:model="{{ $field }}.color" maxlength="150">
                                </label>
                                <flux:error :name="$field.'.color'" />
                            @endif
                        </td>
                        <td>
                            <label><span>{{ __('Qty/Vol') }}</span>
                                <input type="text" inputmode="decimal" wire:model="{{ $field }}.quantity" data-material-quantity
                                    data-test="line-material-quantity-{{ $index }}" class="substrate-control">
                            </label>
                            <flux:error :name="$field.'.quantity'" />
                        </td>
                        <td>
                            <label><span>{{ __('Unit Price') }}</span>
                                <input type="text" inputmode="decimal" wire:model="{{ $field }}.unit_price" @readonly(! $this->rateEditable)
                                    data-test="line-material-price-{{ $index }}" class="substrate-control read-only:bg-slate-50">
                            </label>
                            <flux:error :name="$field.'.unit_price'" />
                        </td>
                        <td>
                            <label><span>{{ __('Cost') }}</span>
                                <output class="substrate-control" data-test="line-material-cost-{{ $index }}"
                                    title="{{ __('Rows round up for display. The line total uses unrounded costs.') }}"
                                    x-text="formatted(amount($wire.lineItemForm.materials?.[{{ $index }}]?.quantity, $wire.lineItemForm.materials?.[{{ $index }}]?.unit_price))"></output>
                            </label>
                        </td>
                        <td>
                            <flux:dropdown position="bottom" align="start">
                                <button type="button" class="grid size-10 place-items-center rounded hover:bg-slate-100" data-test="line-material-actions-{{ $index }}"
                                    aria-label="{{ __('Actions for :name', ['name' => $name]) }}"><flux:icon.ellipsis-horizontal /></button>
                                <flux:menu class="min-w-[146px]! rounded! p-0! text-(--quote-ink) [&_[data-flux-menu-item]]:min-h-12 [&_[data-flux-menu-item]]:px-3 [&_[data-flux-menu-item]]:text-base [&_[data-flux-menu-item]]:font-normal">
                                    <flux:menu.item x-on:click="browseProducts({{ $index }})">{{ __('Change Product') }}</flux:menu.item>
                                    <flux:menu.item variant="danger" wire:click="removeLineMaterial({{ $index }})" data-test="line-material-remove-{{ $index }}">{{ __('Remove') }}</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </td>
                    </tr>
                @endforeach
            @endif
        </tbody>
    </table>
    <div x-cloak x-show="showCosts && $wire.lineItemForm.materials?.length" class="my-2 rounded bg-slate-50 p-3 text-sm" data-test="line-exact-costs">
        {{ __('The line total rounds up once after adding these costs to the base price.') }}
        <div class="mt-1 font-medium tabular-nums" x-text="costBreakdown($wire.lineItemForm.materials)"></div>
    </div>
    <button type="button" class="my-1 text-sm text-blue-600 md:hidden" x-show="$wire.lineItemForm.materials?.length"
        x-on:click="showCosts = !showCosts" x-bind:aria-expanded="showCosts">{{ __('Unrounded costs') }}</button>
    <button class="quote-add w-full" type="button" x-on:click="browseProducts()" data-product-add data-test="line-add-material">
        <flux:icon.plus variant="micro" /> {{ __('Add Materials') }}
    </button>
</section>
