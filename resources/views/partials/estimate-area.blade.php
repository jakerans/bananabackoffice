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
    x-bind:class="{ 'quote-wide': !showPicker }"
    x-on:close="choosing = null; query = ''">
    @include('partials.estimate-template-picker', [
        'heading' => $addingOption ? __('Create Area Option') : __('Create Area'),
        'templates' => $this->areaTemplates,
        'custom' => __('Custom Area'),
        'binding' => 'areaForm.area_template_id',
        'test' => 'area-template',
    ])

    <form wire:key="area-details-{{ $areaForm['id'] ?? 'new' }}" wire:submit="stageRoomDetails" x-show="!showPicker" x-cloak>
        <h2 class="quote-heading">{{ __('Area Details') }}</h2>
        <div class="quote-content space-y-5">
            <fieldset>
                <legend class="mb-2 text-xs font-medium">{{ __('Area Type') }}</legend>
                <div class="flex flex-wrap gap-x-6 gap-y-2">
                    @foreach (['room' => __('Room (4 Walls)'), 'surface' => __('Surface (Single-Wall)')] as $shape => $label)
                        <label class="flex items-center gap-2">
                            <input class="size-4 accent-[#0969ed]" type="radio" value="{{ $shape }}" wire:model="areaForm.shape" name="room-shape">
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
                <h3 class="mb-3 text-sm font-medium">{{ __('Calculated From Measurements') }}</h3>
                <dl class="grid grid-cols-2 gap-3 tabular-nums sm:grid-cols-4">
                    @foreach (['Linear (ft)' => 'linear', 'Walls (SQFT)' => 'linear * $wire.areaForm.height', 'Ceiling (SQFT)' => '$wire.areaForm.width * $wire.areaForm.length', 'Floor (SQFT)' => '$wire.areaForm.width * $wire.areaForm.length'] as $label => $formula)
                        <div>
                            <dt class="mb-1.5 text-xs font-medium">{{ __($label) }}</dt>
                            <dd class="min-h-10 rounded border border-slate-200 bg-slate-50 px-3 py-2 text-sm" x-text="measurement({{ $formula }})"></dd>
                        </div>
                    @endforeach
                </dl>
            </div>
            <div>
                <flux:textarea wire:model="areaForm.description" :label="__('Description')" rows="3" maxlength="5000" />
                <p class="mt-1.5 text-xs text-slate-500">{{ __('Unless specified, the area description will be generated based on substrates added.') }}</p>
            </div>
            <flux:checkbox wire:model="areaForm.is_closet" :label="__('This is a closet')" data-test="area-is-closet" />
        </div>
        <div class="quote-footer flex items-center justify-between gap-3">
            @if ($roomDetails === [])
                <flux:button type="button" variant="ghost" icon="chevron-left" x-on:click="choosing = true">{{ __('Back') }}</flux:button>
                <flux:button type="submit" variant="primary" icon:trailing="chevron-right" data-test="area-next">{{ __('Next') }}</flux:button>
            @else
                <flux:modal.close><flux:button type="button" variant="ghost">{{ __('Cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('Done') }}</flux:button>
            @endif
        </div>
    </form>
</flux:modal>

@include('partials.estimate-room')
