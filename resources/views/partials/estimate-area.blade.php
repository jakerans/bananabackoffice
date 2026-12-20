<flux:modal name="estimate-area" class="w-full max-w-lg"
    x-data="{
        choosing: null,
        query: '',
        get showPicker() { return this.choosing ?? !($wire.areaForm.id || $wire.areaForm.area_template_id) },
        get linear() {
            const { width, length, shape } = $wire.areaForm
            return shape === 'surface' ? Number(length) : 2 * (Number(width) + Number(length))
        },
        measurement(amount) { return Number.isFinite(amount) ? amount.toLocaleString('en-US', { maximumFractionDigits: 4 }) : '—' }
    }"
    x-on:close="choosing = null; query = ''">
    @include('partials.estimate-template-picker', [
        'heading' => $addingOption ? __('Create Area Option') : __('Create Area'),
        'templates' => $this->areaTemplates,
        'custom' => __('Custom Area'),
        'binding' => 'areaForm.area_template_id',
        'test' => 'area-template',
    ])

    <form wire:key="area-details-{{ $areaForm['id'] ?? 'new' }}" wire:submit="{{ $areaForm['id'] === null ? 'saveAreaAndContinue' : 'saveArea' }}" x-show="!showPicker" x-cloak class="flex flex-col gap-4">
        <flux:heading size="lg">{{ __('Area Details') }}</flux:heading>
        <flux:select wire:model="areaForm.shape" :label="__('Area Type')">
            <flux:select.option value="room">{{ __('Room (4 Walls)') }}</flux:select.option>
            <flux:select.option value="surface">{{ __('Surface (Single-Wall)') }}</flux:select.option>
        </flux:select>
        <flux:input wire:model="areaForm.name" :label="__('Area Name')" data-test="area-name" />
        <flux:error name="areaForm.area_template_id" />
        <div class="grid grid-cols-3 gap-3">
            <flux:input wire:model="areaForm.width" :label="__('Width (ft)')" inputmode="decimal" data-test="area-width" />
            <flux:input wire:model="areaForm.length" :label="__('Length (ft)')" inputmode="decimal" data-test="area-length" />
            <flux:input wire:model="areaForm.height" :label="__('Height (ft)')" inputmode="decimal" data-test="area-height" />
        </div>
        <dl class="grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-3 text-sm tabular-nums sm:grid-cols-4 dark:bg-zinc-900">
            <div>
                <dt class="text-xs text-slate-500">{{ __('Linear (ft)') }}</dt>
                <dd class="mt-1 font-semibold" x-text="measurement(linear)"></dd>
            </div>
            <div>
                <dt class="text-xs text-slate-500">{{ __('Walls (SQFT)') }}</dt>
                <dd class="mt-1 font-semibold" x-text="measurement(linear * $wire.areaForm.height)"></dd>
            </div>
            @foreach ([__('Ceiling (SQFT)'), __('Floor (SQFT)')] as $label)
                <div>
                    <dt class="text-xs text-slate-500">{{ $label }}</dt>
                    <dd class="mt-1 font-semibold" x-text="measurement($wire.areaForm.width * $wire.areaForm.length)"></dd>
                </div>
            @endforeach
        </dl>
        <flux:checkbox wire:model="areaForm.is_closet" :label="__('This is a closet')" data-test="area-is-closet" />
        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-4 dark:border-zinc-700">
            <flux:button type="button" variant="ghost" icon="chevron-left" x-on:click="choosing = true">{{ __('Back') }}</flux:button>
            <div class="flex gap-2">
                @if ($areaForm['id'] === null)
                    <flux:button type="button" wire:click="saveArea" wire:loading.attr="disabled" wire:target="saveArea,saveAreaAndContinue" data-test="save-area">{{ __('Save') }}</flux:button>
                    <flux:button type="submit" variant="primary" icon:trailing="chevron-right" wire:loading.attr="disabled" wire:target="saveArea,saveAreaAndContinue" data-test="area-next">{{ __('Next') }}</flux:button>
                @else
                    <flux:modal.close><flux:button type="button">{{ __('Cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="save-area">{{ __('Done') }}</flux:button>
                @endif
            </div>
        </div>
    </form>
</flux:modal>
