<div x-show="page === 'products'" x-bind:class="{ 'selecting-product': page === 'products' || page === 'custom' }" x-cloak
    class="grid max-h-[calc(100dvh-96px)] grid-rows-[auto_minmax(0,1fr)_auto]" data-test="{{ $target }}-product-picker"
    x-data="{
        moveProduct(direction) {
            const choices = [...this.$root.querySelectorAll('input[type=search], button.quote-choice:enabled')].filter(el => el.offsetHeight)
            const index = choices.indexOf(document.activeElement)
            if (index !== -1) choices[(index + direction + choices.length) % choices.length].focus()
        },
        returnToProducts() {
            if (this.selecting) return
            const dialog = this.$root.closest('dialog')
            const button = this.productIndex === null
                ? dialog.querySelector('[data-product-add]')
                : dialog.querySelectorAll('[data-product-change]')[this.productIndex]
            this.step = 'details'
            this.$nextTick(() => button?.focus())
        }
    }"
    x-on:keydown.right="if ($event.target.matches('button.quote-choice')) moveProduct(1)"
    x-on:keydown.left="if ($event.target.matches('button.quote-choice')) moveProduct(-1)"
    x-on:keydown.down.prevent="moveProduct(1)" x-on:keydown.up.prevent="moveProduct(-1)"
    x-on:keydown.escape.prevent.stop="returnToProducts()">
    <header class="quote-heading relative">
        <h2>{{ __('Select Product') }}</h2>
        <button type="button" class="absolute inset-y-0 end-4 grid w-8 place-items-center text-zinc-500" x-on:click="returnToProducts()" aria-label="{{ __('Close product picker') }}">
            <flux:icon.x-mark class="size-5" />
        </button>
    </header>
    <div class="min-h-0 overflow-y-auto p-4 pt-5">
        <div class="flex flex-wrap items-center gap-4">
            <label class="relative min-w-36 flex-1">
                <flux:icon.magnifying-glass class="absolute top-2 left-2 size-5" />
                <input type="search" x-model="productSearch" data-product-search data-test="{{ $target }}-product-search" class="substrate-control ps-[45px]!"
                    placeholder="{{ __('Search products') }}" aria-label="{{ __('Search products') }}">
            </label>
            @can(\App\Enums\Permission::ManagePricing)
                <button type="button" class="substrate-outline" data-test="{{ $target === 'surface' ? 'new-custom-product' : 'new-line-product' }}"
                    x-on:click="$wire.customPaint = { name: productSearch }; step = 'custom'; $nextTick(() => requestAnimationFrame(() => $refs.customName.focus()))">{{ __('+ Custom Product') }}</button>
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
        <button type="button" class="py-2" x-on:click="returnToProducts()" data-test="{{ $target }}-product-back">{{ __('Back') }}</button>
    </div>
</div>

@can(\App\Enums\Permission::ManagePricing)
    <form x-show="page === 'custom'" x-cloak x-on:submit.prevent="$wire.{{ $target === 'surface' ? 'createSurfaceProduct' : 'createLineProduct' }}(productIndex)"
        x-on:keydown.escape.prevent.stop="$refs.productBack.click()" data-test="{{ $target === 'surface' ? 'custom-product' : 'custom-line-product' }}">
        <header class="quote-heading relative">
            <h2>{{ __('Add Product') }}</h2>
            <button type="button" class="absolute inset-y-0 end-4 grid w-8 place-items-center text-zinc-500" x-on:click="step = 'details'" wire:loading.attr="disabled" aria-label="{{ __('Close product editor') }}">
                <flux:icon.x-mark class="size-5" />
            </button>
        </header>
        <div class="quote-content grid gap-5 sm:grid-cols-6">
            <label class="substrate-field sm:col-span-3">{{ __('Label or Name') }} <span aria-hidden="true" class="text-red-600">*</span>
                <input class="substrate-control" x-ref="customName" wire:model="customPaint.name" maxlength="150" required>
                <flux:error name="customPaint.name" />
            </label>
            <label class="substrate-field sm:col-span-3">{{ __('Color') }}
                <input class="substrate-control" type="text" wire:model="customPaint.color" maxlength="150">
                <flux:error name="customPaint.color" />
            </label>
            @foreach (['coverage_area' => __('Coverage (sqft/gal)'), 'coverage_length' => __('Coverage (lnft/gal)'), 'coverage_each' => __('Coverage (gal/item)'), 'price' => __('Price ($/gal)')] as $field => $label)
                <label class="substrate-field sm:col-span-2">{{ $label }}
                    <input class="substrate-control" type="text" wire:model="customPaint.{{ $field }}" inputmode="decimal" @required($field === 'price') placeholder="{{ $field === 'price' ? '' : '0' }}">
                    <flux:error :name="'customPaint.'.$field" />
                </label>
            @endforeach
            <label class="substrate-field sm:col-span-2">{{ __('Unit') }}
                <input class="substrate-control" type="text" value="gal" readonly>
            </label>
        </div>
        <footer class="quote-footer flex-wrap">
            <button type="button" x-ref="productBack" x-on:click="step = 'products'; $nextTick(() => $el.closest('dialog').querySelector('[data-product-search]').focus())" wire:loading.attr="disabled">{{ __('Back') }}</button>
            <p class="order-last w-full text-sm text-slate-600 sm:order-none sm:w-auto sm:min-w-0 sm:flex-1 sm:text-center">
                {{ __('Save adds the product to :book for :type. Color stays on this estimate.', ['book' => $estimate->priceBook?->label(), 'type' => $estimate->estimate_type->label()]) }}
            </p>
            <button class="substrate-confirm" type="submit" wire:loading.attr="disabled">{{ __('Save') }}</button>
        </footer>
    </form>
@endcan
