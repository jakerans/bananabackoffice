<flux:modal name="estimate-area" class="quote-dialog"
    x-data="{
        choosing: null,
        query: '',
        get showPicker() { return this.choosing ?? !($wire.roomDetails.name || $wire.areaForm.id || $wire.areaForm.area_template_id) },
        get linear() {
            const { width, length, shape } = $wire.areaForm
            return shape === 'surface' ? Number(length) : 2 * (Number(width) + Number(length))
        },
        measurement(amount) { return Number.isFinite(amount) ? amount.toLocaleString('en-US', { maximumFractionDigits: 4 }) : '—' }
    }"
    x-on:close="choosing = null; query = ''">
    @include('partials.estimate-template-picker', [
        'heading' => __('Create Area'),
        'templates' => $this->areaTemplates,
        'custom' => __('Custom Area'),
        'binding' => 'areaForm.area_template_id',
        'test' => 'area-template',
    ])

    <form x-bind:class="{ 'quote-wide': !showPicker }" x-effect="if (!showPicker) $nextTick(() => $el.querySelector('[data-test=area-name]').focus())" wire:key="area-details-{{ $areaForm['id'] ?? 'new' }}" wire:submit="stageRoomDetails" x-bind:hidden="showPicker" x-cloak>
        <h2 class="quote-heading">{{ __('Area Details') }}</h2>
        <div class="quote-content space-y-7 sm:px-4! sm:pt-9!">
            <fieldset class="sm:flex sm:items-center sm:gap-10 sm:pb-6">
                <legend class="mb-2 text-xs font-medium sm:float-left sm:mb-0">{{ __('Area Type') }}</legend>
                <div class="flex flex-wrap gap-x-6 gap-y-2">
                    @foreach (['room' => __('Room (4 Walls)'), 'surface' => __('Surface (Single-Wall)')] as $shape => $label)
                        <label class="flex items-center gap-4 text-base">
                            <input class="size-5 accent-[#0969ed]" type="radio" value="{{ $shape }}" wire:model="areaForm.shape" name="room-shape">
                            {{ $label }}
                        </label>
                    @endforeach
                </div>
                <flux:error name="areaForm.shape" />
            </fieldset>
            <div class="grid grid-cols-3 gap-3 sm:grid-cols-6">
                <div class="col-span-3">
                    <flux:input wire:model="areaForm.name" :label="__('Area Name')" data-test="area-name" />
                    <flux:error name="areaForm.area_template_id" />
                </div>
                <flux:input wire:model="areaForm.width" :label="__('Width (ft)')" inputmode="decimal" data-test="area-width" />
                <flux:input wire:model="areaForm.length" :label="__('Length (ft)')" inputmode="decimal" data-test="area-length" />
                <flux:input wire:model="areaForm.height" :label="__('Height (ft)')" inputmode="decimal" data-test="area-height" />
            </div>
            <div>
                <h3 class="mb-3 text-xs font-medium">{{ __('Calculated From Measurements') }}</h3>
                <dl class="grid grid-cols-2 gap-3 tabular-nums sm:grid-cols-4">
                    @foreach (['Linear (ft)' => 'linear', 'Walls (SQFT)' => 'linear * $wire.areaForm.height', 'Ceiling (SQFT)' => '$wire.areaForm.width * $wire.areaForm.length', 'Floor (SQFT)' => '$wire.areaForm.width * $wire.areaForm.length'] as $label => $formula)
                        <div>
                            <dt class="mb-1.5 text-xs font-medium">{{ __($label) }}</dt>
                            <dd class="min-h-10 rounded border border-slate-300 bg-white px-3 py-2 text-base" x-text="measurement({{ $formula }})"></dd>
                        </div>
                    @endforeach
                </dl>
            </div>
            <x-estimate-rich-text wire:model="areaForm.description" :label="__('Description')" :reset="true" :reset-text="$this->roomSummary"
                :hint="__('Unless specified, the area description will be generated based on substrates added.')" />
            <flux:checkbox wire:model="areaForm.is_closet" :label="__('This is a closet')" data-test="area-is-closet" />
        </div>
        <div class="quote-footer flex items-center justify-between gap-3">
            @if ($roomDetails === [])
                <flux:button type="button" variant="ghost" x-on:click="choosing = true">{{ __('Back') }}</flux:button>
            @else
                <flux:modal.close><flux:button type="button" variant="ghost">{{ __('Back') }}</flux:button></flux:modal.close>
            @endif
            <flux:button type="submit" variant="primary" data-test="area-next">{{ __('Next') }}</flux:button>
        </div>
    </form>
</flux:modal>

@include('partials.estimate-room')
