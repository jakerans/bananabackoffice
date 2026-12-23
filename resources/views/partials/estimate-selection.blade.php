<div x-cloak x-show="checked.length" data-test="selection-bar" x-ref="selectionBar"
     class="fixed inset-x-0 bottom-0 z-30 bg-(--quote-blue) px-3 text-base font-medium text-white">
    <div class="mx-auto grid min-h-[60px] max-w-[1590px] grid-cols-2 items-center gap-1 py-1 md:grid-cols-[1fr_auto_1fr]">
        <span aria-live="polite" class="max-md:text-sm" x-text="checked.length + (checked.length === 1 ? ' Estimate selected' : ' Estimates selected')"></span>
        <div class="col-span-2 row-start-2 flex flex-wrap items-center justify-center gap-x-3 md:col-span-1 md:col-start-2 md:row-start-1 md:gap-x-8 [&_button]:inline-flex [&_button]:min-h-10 [&_button]:items-center [&_button]:gap-2 [&_button]:rounded [&_button]:px-1 [&_button:hover]:bg-black/15">
            <button type="button" data-test="export-selected" x-on:click="$wire.exportSelected(checked)" wire:loading.attr="disabled">
                <flux:icon.arrow-down-tray variant="micro" />{{ __('Export') }}
            </button>
            <button type="button" data-test="bulk-archive" x-show="canChange && allActive" x-on:click="$wire.reviewBulk(checked, 'archive')" wire:loading.attr="disabled">
                <flux:icon.archive-box variant="micro" />{{ __('Archive') }}
            </button>
            <button type="button" data-test="bulk-unarchive" x-show="canChange && allArchived" x-on:click="$wire.reviewBulk(checked, 'unarchive')" wire:loading.attr="disabled">
                <flux:icon.arrow-up-tray variant="mini" />{{ __('Unarchive') }}
            </button>
            <button type="button" data-test="bulk-delete" x-show="canChange" x-on:click="$wire.reviewBulk(checked, 'delete')" wire:loading.attr="disabled">
                <flux:icon.trash variant="micro" />{{ __('Delete') }}
            </button>
        </div>
        <button type="button" data-test="deselect-all" class="min-h-10 justify-self-end max-md:text-sm"
            x-on:click="selected[0]?.focus({ preventScroll: true }); checked = []">{{ __('Deselect All') }}</button>
    </div>
</div>

@if (! $bulkReview && $errors->has('bulkAction'))
    <div role="alert" data-test="selection-error" class="fixed inset-x-0 z-40 border-t border-red-200 bg-white px-4 py-3 text-center"
        x-bind:style="{ bottom: checked.length ? $refs.selectionBar.offsetHeight + 'px' : '0' }">
        <flux:error name="bulkAction" />
        <button type="button" class="ms-3 text-sm underline" wire:click="dismissSelectionError">{{ __('Dismiss') }}</button>
    </div>
@endif

@php
    $operation = $bulkReview['action'] ?? 'archive';
    $verb = match ($operation) {
        'edit' => __('Unarchive and edit'),
        'duplicate' => __('Confirm'),
        'unarchive' => __('Unarchive'),
        'delete' => __('Delete'),
        default => __('Archive'),
    };
    $ids = array_keys($bulkReview['items'] ?? []);
    $archiveBatch = count($ids) > 1 && in_array($operation, ['archive', 'unarchive'], true);
    $confirmLabel = $archiveBatch ? __("Yes, I'm Sure") : $verb;
@endphp

<x-confirmation-modal name="estimate-bulk-action" :estimate-dialog="true"
    :title="match (true) {
        $operation === 'duplicate' => __('Duplicate Estimate'),
        $archiveBatch => __('Are you sure?'),
        count($ids) === 1 => __(':verb estimate #:id?', ['verb' => $verb, 'id' => $ids[0]]),
        default => __(':verb :count estimates?', ['verb' => $verb, 'count' => count($ids)]),
    }"
    :description="match ($operation) {
        'edit' => __('Return this draft to the active list and open the editor. Previously sent customer links will stay closed.'),
        'duplicate' => __('Duplicate estimate #:id with work, options and prices only. Check tax on the new draft.', ['id' => $ids[0]]),
        'unarchive' => __('Return the selected drafts to the active list. Previously sent customer links will stay closed.'),
        'delete' => __('Remove these drafts from Estimates and close their customer links. You can restore deleted drafts from each lead.'),
        default => __('Archive these drafts and close their customer links. You can unarchive them from Estimates or from each lead.'),
    }"
    action="confirmBulk" :confirm-label="$confirmLabel" :confirm-variant="$operation === 'delete' ? 'danger' : 'primary'"
    confirm-test="confirm-bulk-action" :error="['bulkAction', 'draftAction', 'estimateType']">
    @if ($operation === 'duplicate')
        @php($copySource = $this->entries->getCollection()->firstWhere('estimate.id', $ids[0])['estimate'] ?? null)
        @if ($copySource)
            @include('partials.estimate-duplicate-preview')
        @endif
    @elseif (count($ids) > 1)
        <p class="text-sm tabular-nums">{{ '#'.implode(', #', $ids) }}</p>
    @endif
</x-confirmation-modal>
