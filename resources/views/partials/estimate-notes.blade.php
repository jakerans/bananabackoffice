<section class="space-y-4 p-4 text-sm" data-test="estimate-notes">
    <header class="border-b border-slate-200 pb-4">
        <h2 class="text-xl font-medium">{{ __('Estimator Notes') }}</h2>
        <p class="mt-1 text-slate-600">{{ __('Only staff can see these notes. They stay off the customer estimate and work order.') }}</p>
    </header>
    @if ($editable && $noteField === 'internal_notes')
        <form wire:submit="saveEstimateNote">
            <x-estimate-rich-text wire:model="noteText" :label="__('Estimator Notes')" :hide-label="true" :initial="$estimate->internal_notes" />
            <div x-cloak x-show="$wire.noteText !== ($wire.originalNote ?? '')" class="mt-4 flex items-center justify-between gap-3">
                <flux:button variant="ghost" type="button" wire:click="editEstimateNote('internal_notes')">{{ __('Cancel') }}</flux:button>
                <flux:button variant="primary" type="submit" wire:loading.attr="disabled">{{ filled($estimate->internal_notes) ? __('Save') : __('Add Note') }}</flux:button>
            </div>
        </form>
    @else
        <div class="estimate-prose">{{ \App\Support\Pricing\EstimateText::html($estimate->internal_notes) }}</div>
        @if ($editable)
            <flux:button wire:click="editEstimateNote('internal_notes')">{{ __('Edit') }}</flux:button>
        @endif
    @endif
</section>
