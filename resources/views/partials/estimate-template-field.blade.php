@if ($this->editable)
    @php($currentTemplate = $this->savedEstimateTemplates->find($this->option->estimate_template_id))
    <dt>{{ __('Template') }}</dt>
    <dd class="min-w-0">
        <flux:dropdown position="bottom" align="start" class="w-full min-w-0">
            <flux:button type="button" size="sm" icon="document-duplicate" variant="ghost" class="w-full min-w-0 justify-start! ps-0! text-sm! font-normal! [&>span]:truncate" data-test="estimate-template">
                {{ $currentTemplate?->name ?? __('Select template') }}
            </flux:button>
            <flux:menu class="max-h-80 max-w-72 overflow-y-auto">
                @foreach ($this->savedEstimateTemplates as $template)
                    <flux:menu.item wire:click="reviewEstimateTemplate('{{ $template->selection() }}')" wire:key="use-{{ $template->selection() }}">
                        {{ $template->name }}
                    </flux:menu.item>
                @endforeach
                @if ($this->savedEstimateTemplates->isNotEmpty())
                    <flux:menu.separator />
                @endif
                <flux:menu.item icon="plus" wire:click="openSaveEstimateTemplate" data-test="template-save-new">{{ __('Save as Template') }}</flux:menu.item>
            </flux:menu>
        </flux:dropdown>
        @if ($templateReview === null || $templateReview['selection'] === null && $templateReview['mode'] === 'apply')
            <flux:error name="template" />
        @endif
    </dd>
@endif
