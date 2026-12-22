<div x-show="page === 'products'" x-cloak class="grid max-h-[calc(100dvh-96px)] grid-rows-[auto_minmax(0,1fr)_auto]" data-test="{{ $target }}-product-picker">
    <header class="quote-heading relative">
        <h2>{{ __('Select Product') }}</h2>
        <button type="button" class="absolute inset-y-0 end-4 grid w-8 place-items-center text-zinc-500" x-on:click="step = 'details'" aria-label="{{ __('Close product picker') }}">
            <flux:icon.x-mark class="size-5" />
        </button>
    </header>
    <div class="min-h-0 overflow-y-auto p-4">
        <div class="flex flex-wrap items-center gap-4">
            <label class="relative min-w-36 flex-1">
                <flux:icon.magnifying-glass class="absolute top-2 left-2 size-5" />
                <input type="search" x-model="productSearch" data-test="{{ $target }}-product-search" class="substrate-control ps-[45px]!"
                    placeholder="{{ __('Search products') }}" aria-label="{{ __('Search products') }}">
            </label>
            @can(\App\Enums\Permission::ManagePricing)
                <button type="button" class="substrate-outline" data-test="{{ $target === 'surface' ? 'new-custom-product' : 'new-line-product' }}"
                    x-on:click="$wire.customPaint = { name: productSearch }; step = 'custom'; $nextTick(() => $refs.customName.focus())">{{ __('+ Custom Product') }}</button>
            @endcan
        </div>
        <h3 class="mt-4 mb-5">{{ __('Product') }}</h3>
        <div class="grid gap-3">
            @foreach ($this->paints as $product)
                <button type="button" class="quote-choice" x-bind:disabled="selecting"
                    x-show="$el.textContent.toLowerCase().includes(productSearch.trim().toLowerCase())"
                    wire:key="{{ $target === 'surface' ? 'select-product' : 'line-product' }}-{{ $product->id }}" x-on:click="pickProduct({{ $product->id }})">{{ $product->name }}</button>
            @endforeach
            <p x-show="!Array.from($el.parentElement.querySelectorAll('button')).some(row => row.textContent.toLowerCase().includes(productSearch.trim().toLowerCase()))">
                {{ __('No matching products.') }}
            </p>
        </div>
    </div>
    <div class="quote-footer">
        <button type="button" class="py-2" x-on:click="step = 'details'" data-test="{{ $target }}-product-back">{{ __('Back') }}</button>
    </div>
</div>

@can(\App\Enums\Permission::ManagePricing)
    <form x-show="page === 'custom'" x-cloak x-on:submit.prevent="$wire.{{ $target === 'surface' ? 'createSurfaceProduct' : 'createLineProduct' }}(productIndex)" data-test="{{ $target === 'surface' ? 'custom-product' : 'custom-line-product' }}">
        <h2 class="quote-heading">{{ __('Custom Product') }}</h2>
        <div class="quote-content grid gap-5 sm:grid-cols-2">
            <p class="sm:col-span-2">{{ __('Saving adds this product to :book for :type, even if you cancel this edit.', ['book' => $estimate->priceBook?->label(), 'type' => $estimate->estimate_type->label()]) }}</p>
            <label class="substrate-field">{{ __('Name') }}
                <input class="substrate-control" x-ref="customName" wire:model="customPaint.name" maxlength="150" required>
                <flux:error name="customPaint.name" />
            </label>
            <flux:input wire:model="customPaint.price" :label="__('Unit Price ($/gal)')" inputmode="decimal" required />
            <flux:input wire:model="customPaint.coverage_area" :label="__('Coverage (sq ft/gal)')" inputmode="decimal" />
            <flux:input wire:model="customPaint.coverage_length" :label="__('Coverage (ft/gal)')" inputmode="decimal" />
            <flux:input wire:model="customPaint.coverage_each" :label="__('Coverage (gal/item)')" inputmode="decimal" />
        </div>
        <footer class="quote-footer">
            <button type="button" x-on:click="step = 'products'" wire:loading.attr="disabled">{{ __('Back') }}</button>
            <button class="substrate-confirm" type="submit" wire:loading.attr="disabled">{{ __('Save to price book and select') }}</button>
        </footer>
    </form>
@endcan
