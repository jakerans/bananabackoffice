@use('App\Models\Estimate')
@use('App\Enums\EstimateType')

<h2 class="quote-heading">{{ __('Create New Estimate') }}</h2>
<div class="quote-content space-y-4 px-6! pb-10!">
    @if ($estimateType !== '')
        @php([$quotes, $starters] = collect($this->estimateTemplates)->partition(fn ($template, $key) => str_starts_with($key, 'estimate:')))
        <div wire:key="estimate-templates-{{ $estimateType }}" data-test="estimate-templates">
            <h3 class="mb-5">{{ __('Estimate Template') }}</h3>
            <div class="quote-choices gap-3!">
                <button type="button" wire:click="start" wire:loading.attr="disabled" data-test="empty-quote" class="quote-choice">{{ __('Empty Quote') }}</button>
                @foreach ($quotes as $key => $template)
                    <button type="button" wire:click="start('{{ $key }}')" wire:key="starter-{{ $key }}" wire:loading.attr="disabled"
                            class="quote-choice" data-test="quote-template">{{ $template['name'] }}</button>
                @endforeach
            </div>
        </div>
    @endif
    <div wire:key="estimate-types-{{ $estimateType }}" data-test="estimate-type">
        <h3>{{ __('Estimate Type') }}</h3>
        <p class="mb-2 text-[#546378]">{{ __('Rates, Line Items, and Areas are filtered by estimate type') }}</p>
        <div class="quote-choices">
            @foreach (Estimate::offeredTypes() as $type)
                @continue($estimateType !== '' && $estimateType !== $type->value)
                <button type="button" wire:click="$set('estimateType', '{{ $estimateType === '' ? $type->value : '' }}')" wire:loading.attr="disabled"
                        aria-pressed="{{ $estimateType === $type->value ? 'true' : 'false' }}" class="quote-choice">
                    {{ $type === EstimateType::ResidentialInterior ? __('Interior') : __('Exterior') }}
                </button>
            @endforeach
        </div>
    </div>
    @if ($estimateType !== '' && $starters->isNotEmpty())
        <details x-data="{ query: '' }">
            <summary class="cursor-pointer py-2 text-slate-600">{{ __('Start from an area or line item') }}</summary>
            <flux:input type="search" x-model="query" icon="magnifying-glass" :placeholder="__('Search')" :aria-label="__('Search templates')" />
            <div class="quote-choices mt-3 max-h-[35dvh] overflow-y-auto">
                @foreach ($starters as $key => $template)
                    <button type="button" wire:click="start('{{ $key }}')" wire:key="starter-{{ $key }}" wire:loading.attr="disabled"
                            x-show="$el.textContent.toLowerCase().includes(query.trim().toLowerCase())" class="quote-choice">
                        {{ $template['name'] }} <span class="ms-auto text-xs text-slate-500">{{ $template['kind'] }}</span>
                    </button>
                @endforeach
            </div>
        </details>
    @endif
    <flux:error name="estimateType" />
</div>
@if ($estimateType !== '')
    <div class="quote-footer">
        <flux:button type="button" variant="ghost" wire:click="openNewEstimate">{{ __('Back') }}</flux:button>
    </div>
@endif
