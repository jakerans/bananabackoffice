@php($draftAction = $draftReview['action'] ?? 'duplicate')
<x-confirmation-modal :estimate-dialog="true"
    name="estimate-draft-action"
    :title="match ($draftAction) {
        'archive' => __('Archive estimate #:id?', ['id' => $draftId]),
        'delete' => __('Delete estimate #:id?', ['id' => $draftId]),
        default => __('Duplicate Estimate'),
    }"
    :description="$draftAction === 'duplicate'
        ? __('Duplicate estimate #:id with work, options and prices only. Check tax on the new draft.', ['id' => $draftId])
        : __('This draft will leave the active list and customer links will stop working. You can restore it under Archived and deleted drafts on the lead.')"
    action="confirmDraftAction"
    :confirm-label="match ($draftAction) {
        'archive' => __('Archive'),
        'delete' => __('Delete'),
        default => __('Confirm'),
    }"
    :confirm-variant="$draftAction === 'delete' ? 'danger' : 'primary'"
    confirm-test="confirm-draft-action"
    error="draftAction"
>
    @if (($draftReview['action'] ?? null) === 'duplicate' && $copySource)
        @include('partials.estimate-duplicate-preview')
    @endif
</x-confirmation-modal>
