@use('App\Actions\Estimates\SaveEstimateNote')

@php
    $label = __(SaveEstimateNote::FIELDS[$field]);
    $saved = $this->estimate->getAttribute($field);
    $canEditNote = $this->editable || ($field === 'crew_note' && auth()->user()->can('updateSoldCrewNote', $this->estimate));
@endphp

<div wire:key="estimate-note-{{ $field }}" @class(['relative min-w-0', 'space-y-4 pb-4' => $noteField === $field, 'space-y-2' => $noteField !== $field])>
    <h3 class="flex items-center gap-2 text-[15px] font-medium">
        <flux:icon :name="$icon" variant="micro" class="text-slate-700" />
        {{ $label }}
    </h3>
    @if ($canEditNote && $noteField === $field)
        <div wire:key="work-note-editor-{{ $field }}" data-test="editing-{{ $field }}"
            x-data="{
                saving: false,
                async save() {
                    if (this.saving || this.$wire.noteField !== '{{ $field }}') return
                    this.saving = true
                    try { await this.$wire.saveEstimateNote('{{ $field }}') } finally { this.saving = false }
                }
            }"
            x-init="$nextTick(() => $el.querySelector('[contenteditable]')?.focus())"
            x-on:focusout="if ($event.relatedTarget && !$el.contains($event.relatedTarget)) save()"
            x-on:click.outside="save()"
            x-on:keydown.ctrl.enter.prevent="save()"
            x-on:keydown.meta.enter.prevent="save()"
            x-on:keydown.escape.stop.prevent="$wire.cancelWorkOrderNote('{{ $field }}')"
            class="[&_.estimate-prose]:min-h-[87px]!">
            <x-estimate-rich-text wire:model="noteText" :label="$label" :hide-label="true" :initial="$noteText" />
            <div class="mt-2 flex justify-end gap-2" x-cloak x-show="$wire.noteText !== ($wire.originalNote ?? '')">
                <flux:button type="button" size="sm" variant="ghost" wire:click="cancelWorkOrderNote('{{ $field }}')" x-bind:disabled="saving">{{ __('Cancel') }}</flux:button>
                <flux:button type="button" size="sm" variant="primary" x-on:click="save()" x-bind:disabled="saving">{{ __('Save') }}</flux:button>
            </div>
        </div>
    @elseif ($canEditNote)
        <button type="button" data-test="edit-{{ $field }}" wire:click="editEstimateNote('{{ $field }}')" @class(['group flex items-start gap-1 rounded-md py-1 text-left hover:bg-slate-50 hover:text-blue-700', 'font-medium text-blue-700 hover:underline' => blank($saved) && $field === 'crew_note', 'text-slate-500' => filled($saved) || $field !== 'crew_note', 'absolute end-0 top-0' => ($hasProducts ?? false) && blank($saved), 'w-full' => ! ($hasProducts ?? false) || filled($saved)]) aria-label="{{ filled($saved) ? __('Edit :label', ['label' => $label]) : $placeholder }}">
            @if (filled($saved))
                <span class="estimate-prose min-w-0 flex-1">{{ \App\Support\Pricing\EstimateText::html($saved, links: false) }}</span>
                <flux:icon.pencil-square variant="micro" class="text-slate-400 group-hover:text-blue-700" />
            @elseif ($hasProducts ?? false)
                <flux:icon.pencil-square variant="micro" /><span class="sr-only">{{ $placeholder }}</span>
            @else
                <flux:icon.plus variant="micro" />{{ $placeholder }}
            @endif
        </button>
    @elseif (filled($saved))
        <div class="estimate-prose">{{ \App\Support\Pricing\EstimateText::html($saved) }}</div>
    @elseif (! ($hasProducts ?? false))
        <p class="text-slate-500">{{ $field === 'crew_note' ? __('No crew note') : __('None') }}</p>
    @endif
</div>
