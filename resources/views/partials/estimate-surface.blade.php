@use('App\Enums\RateCalculation')
@use('App\Enums\RateMeasure')
@use('App\Support\Pricing\Decimal')

@php
    $category = $this->categories->firstWhere('id', (int) $surfaceForm['category_id']);
    $otherAreas = $this->option->areas
        ->where('id', '!=', (int) $surfaceForm['area_id'])
        ->where('scope_status', '!=', 'archived')
        ->when($addingOption, fn ($areas) => $areas->where('scope_status', 'included'));
@endphp

<flux:modal name="estimate-surface" class="quote-dialog"
    x-data="{
        step: null,
        query: '',
        get page() { return this.step ?? ($wire.surfaceForm.production_rate_id ? 'details' : 'categories') },
        matches(text) { return text.toLowerCase().includes(this.query.trim().toLowerCase()) }
    }"
    x-on:close="step = null; query = ''">
    <div x-show="page !== 'details'" x-cloak>
        <h2 class="quote-heading">{{ __('Select Rate') }}</h2>
        <div class="quote-content space-y-4">
            <flux:input type="search" x-model="query" icon="magnifying-glass" :placeholder="__('Search rates')" :aria-label="__('Search rates')" />
            <div x-show="page === 'categories'" class="space-y-2" data-test="surface-category">
                <flux:heading>{{ __('Substrate Category') }}</flux:heading>
                <div class="grid gap-2 sm:grid-cols-2">
                    @forelse ($this->categories as $group)
                        <button type="button" wire:key="category-{{ $group->id }}" wire:loading.attr="disabled"
                                data-rates="{{ $group->rates->pluck('name')->implode(' ') }}"
                                x-show="matches($el.textContent) || matches($el.dataset.rates)"
                                x-on:click="
                                    if (matches($el.textContent)) query = ''
                                    await $wire.$set('surfaceForm.category_id', '{{ $group->id }}')
                                    if ($el.closest('dialog')?.open) step = 'rates'
                                "
                                class="quote-choice">
                            {{ $group->name }}
                        </button>
                    @empty
                        <flux:text class="p-3">{{ __('No rates are available for this estimate type.') }}</flux:text>
                    @endforelse
                    <flux:text x-show="query.trim() && !Array.from($el.parentElement.querySelectorAll('button')).some(row => matches(row.textContent) || matches(row.dataset.rates))" class="p-3">
                        {{ __('No matching rates.') }}
                    </flux:text>
                </div>
            </div>
            <div x-show="page === 'rates'" class="space-y-2" data-test="surface-rate">
                <flux:heading>{{ __('Rate') }} · {{ $category?->name }}</flux:heading>
                <div class="grid gap-2 sm:grid-cols-2">
                    @foreach ($category?->rates ?? [] as $rate)
                        @php
                            $value = Decimal::plain($rate->values()[$rate->uses_coats ? $rate->default_coats - 1 : 0] ?? null);
                            $unit = $rate->measure === RateMeasure::Count ? 'item' : $rate->measure->unit();
                            $suffix = match ($rate->calculation) {
                                RateCalculation::PricePerUnit => '/'.$unit,
                                RateCalculation::FixedHours => ' hrs',
                                RateCalculation::HoursPerUnit => ' hrs/'.$unit,
                                RateCalculation::UnitsPerHour => $rate->measure === RateMeasure::Count ? ' hrs/item' : ' '.$unit.'/hr',
                            };
                        @endphp
                        <button type="button" wire:key="rate-{{ $rate->id }}" wire:loading.attr="disabled"
                                x-show="matches($el.textContent)"
                                x-on:click="
                                    await $wire.selectSurfaceRate({{ $rate->id }})
                                    if ($el.closest('dialog')?.open) { step = 'details'; query = '' }
                                "
                                class="quote-choice">
                            <span>{{ $rate->name }}
                            @if ($value !== null)
                                <span class="mt-0.5 block text-xs text-slate-500">{{ ($rate->calculation === RateCalculation::PricePerUnit ? '$' : '').$value.$suffix }}</span>
                            @endif
                            </span>
                        </button>
                    @endforeach
                    <flux:text x-show="query.trim() && !Array.from($el.parentElement.querySelectorAll('button')).some(row => matches(row.textContent))" class="p-3">
                        {{ __('No matching rates.') }}
                    </flux:text>
                </div>
            </div>
        </div>
        <div class="quote-footer flex items-center justify-between">
            <div x-show="page === 'rates'">
                <flux:button type="button" variant="ghost" icon="chevron-left" x-on:click="step = 'categories'; query = ''">{{ __('Back') }}</flux:button>
            </div>
            <flux:modal.close><flux:button type="button">{{ __('Cancel') }}</flux:button></flux:modal.close>
        </div>
    </div>

    <form wire:key="substrate-details-{{ $stagingSurface ? 'staged' : 'standalone' }}" wire:submit="{{ $stagingSurface ? 'stageRoomSurface' : 'saveSurface' }}" x-show="page === 'details'" x-cloak>
        <h2 class="quote-heading">{{ $this->chosenRate?->name ?? __('Substrate Details') }}</h2>
        <div class="quote-content flex flex-col gap-4">
            @if ($rate = $this->chosenRate)
                <div class="pe-8">

                    <flux:text>{{ $stagingSurface ? $roomDetails['name'] : $this->option->areas->firstWhere('id', (int) $surfaceForm['area_id'])?->name }}</flux:text>
                </div>
                <div class="grid gap-4 sm:grid-cols-2" wire:key="work-fields-{{ $rate->id }}">
                    @if ($rate->measure === RateMeasure::Count)
                        <flux:input wire:model="surfaceForm.quantity" :label="__('Quantity')" inputmode="decimal" data-test="surface-quantity" />
                    @endif
                    @if ($rate->uses_coats)
                        <flux:select wire:model="surfaceForm.coats" :label="__('Coats')" data-test="surface-coats">
                            @foreach (array_keys(array_filter($rate->values(), fn ($value) => $value !== null && (float) $value > 0)) as $index)
                                <flux:select.option :value="(string) ($index + 1)">{{ $index + 1 }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    @if ($rate->calculation !== RateCalculation::PricePerUnit)
                        <flux:select wire:model="surfaceForm.paint_product_id" :label="__('Paint')" data-test="surface-paint">
                            <flux:select.option value="">{{ __('No paint') }}</flux:select.option>
                            @foreach ($this->paints as $paint)
                                <flux:select.option :value="(string) $paint->id" wire:key="paint-{{ $paint->id }}">{{ $paint->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="surfaceForm.prep_hours" :label="__('Prep Hours')" inputmode="decimal" data-test="surface-prep" />
                    @endif
                </div>
            @endif
            @if ($this->chosenRate?->measure !== RateMeasure::Count)
                <flux:error name="surfaceForm.quantity" />
            @endif
            <flux:error name="surfaceForm.production_rate_id" />
            <flux:error name="surfaceForm.scope_status" />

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
        <div class="quote-footer flex items-center justify-between gap-2">
            <flux:button type="button" variant="ghost" icon="chevron-left" x-on:click="step = '{{ $category ? 'rates' : 'categories' }}'">{{ __('Back') }}</flux:button>
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" :disabled="! $this->chosenRate" data-test="save-surface">{{ __('Done') }}</flux:button>
        </div>
    </form>
</flux:modal>
