@use('App\Actions\Estimates\SaveEstimateNote')

@php
    $label = __(SaveEstimateNote::FIELDS[$field]);
    $saved = $this->estimate->getAttribute($field);
@endphp

<div wire:key="estimate-note-{{ $field }}" class="min-w-0 space-y-2">
    <h3 class="flex items-center gap-2 font-medium text-slate-800">
        <flux:icon :name="$icon" variant="micro" class="text-slate-500" />
        {{ $label }}
    </h3>
    @if ($this->editable)
        <button type="button" wire:click="editEstimateNote('{{ $field }}')" class="group flex min-h-10 w-full items-start gap-2 rounded-md p-1 text-left text-slate-600 hover:bg-slate-50 hover:text-blue-700" aria-label="{{ filled($saved) ? __('Edit :label', ['label' => $label]) : $placeholder }}">
            @if (filled($saved))
                <span class="min-w-0 flex-1 whitespace-pre-wrap wrap-anywhere">{{ $saved }}</span>
                <flux:icon.pencil-square variant="micro" class="text-slate-400 group-hover:text-blue-700" />
            @else
                <flux:icon.plus variant="micro" />{{ $placeholder }}
            @endif
        </button>
        <flux:modal name="estimate-note-{{ $field }}" class="w-full md:max-w-lg">
            @if ($noteField === $field)
                <form wire:submit="saveEstimateNote" class="space-y-5">
                    <flux:heading size="lg">{{ $label }}</flux:heading>
                    <flux:text>{{ $field === 'internal_notes' ? __('Only staff with estimate access see this note.') : __('Production reviews these instructions for the crew. Homeowners do not see them.') }}</flux:text>
                    <flux:textarea wire:model="noteText" :aria-label="$label" rows="5" :maxlength="$field === 'internal_notes' ? 4000 : 500" autofocus />
                    <flux:error name="noteText" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button type="button">{{ __('Cancel') }}</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @else
        <p class="whitespace-pre-wrap wrap-anywhere">{{ $saved ?? '—' }}</p>
    @endif
</div>
