@if ($this->editable)
    @php($updating = ($templateReview['mode'] ?? null) === 'save' && $templateReview['selection'] !== null)
    <x-confirmation-modal :estimate-dialog="true"
        name="save-estimate-template"
        :title="__('Edit Template')"
        :description="__('Share areas, measurements, products, options and line items with your location. Remove customer details from names and descriptions first. Notes and customer records stay private.')"
        action="saveEstimateTemplate"
        :confirm-label="$updating ? __('Update Template') : __('Confirm')"
        confirm-variant="primary"
        confirm-test="confirm-save-estimate-template"
        error="template"
        x-on:close="if ($wire.templateReview) $wire.closeTemplateReview()"
    >
        @if (($templateReview['mode'] ?? null) === 'save')
            @php($mine = $this->savedEstimateTemplates->where('created_by', auth()->id()))
            @if ($mine->isNotEmpty())
                <flux:select :label="__('Save as')" wire:change="chooseMyTemplate($event.target.value)">
                    <option value="">{{ __('New Template') }}</option>
                    @foreach ($mine as $template)
                        <option value="{{ $template->selection() }}" @selected($templateReview['selection'] === $template->selection())>{{ $template->name }}</option>
                    @endforeach
                </flux:select>
            @endif
            <div wire:key="template-name-{{ $templateReview['selection'] ?? 'new' }}">
                <flux:input wire:model="templateName" :label="__('Label')" maxlength="150" required />
            </div>
            <flux:input :label="__('Estimate Types')" :value="$shortType" readonly />
            @php($descriptions = $this->option->areas->concat($this->option->lineItems)->filter(fn ($row) => $row->scope_status !== 'archived' && filled($row->description)))
            @if ($descriptions->isNotEmpty())
                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium">{{ __('Include reusable descriptions') }}</legend>
                    <div class="max-h-48 space-y-3 overflow-y-auto">
                        @foreach ($descriptions as $row)
                            <flux:checkbox wire:model="templateDescriptions" value="{{ $row->scopeKey() }}" :label="$row->name" :description="\App\Support\Pricing\EstimateText::plain($row->description)" />
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @if ($updating)
                <flux:text>{{ __('This replaces “:name” for future estimates. Existing estimates stay unchanged.', ['name' => $templateReview['name']]) }}</flux:text>
            @endif
        @endif
    </x-confirmation-modal>

    <x-confirmation-modal :estimate-dialog="true"
        name="apply-estimate-template"
        :title="__('Are you sure?')"
        :description="__('Changing the template of this estimate will replace all items (Areas & Line Items).')"
        action="applyEstimateTemplate"
        :confirm-label="__('Yes, I’m Sure')"
        confirm-test="confirm-apply-estimate-template"
        error="template"
        x-on:close="if ($wire.templateReview) $wire.closeTemplateReview()"
    >
        @if (($templateReview['mode'] ?? null) === 'apply')
            <flux:text>{{ __('Use “:name” with current products and rates. Previous items move to Archived.', ['name' => $templateReview['name']]) }}</flux:text>
        @endif
    </x-confirmation-modal>
@endif
