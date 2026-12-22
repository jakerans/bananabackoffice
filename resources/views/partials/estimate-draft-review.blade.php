@php($draftAction = $draftReview['action'] ?? 'duplicate')
<x-confirmation-modal :estimate-dialog="true"
    name="estimate-draft-action"
    :title="match ($draftAction) {
        'archive' => __('Archive estimate #:id?', ['id' => $draftId]),
        'delete' => __('Delete estimate #:id?', ['id' => $draftId]),
        default => __('Duplicate estimate #:id?', ['id' => $draftId]),
    }"
    :description="$draftAction === 'duplicate'
        ? __('Create a draft for this lead with the current work, options and prices. Notes, files, delivery history and QuickBooks links stay with the original. Check tax on the new draft.')
        : __('This draft will leave the active list and customer links will stop working. You can restore it under Archived and deleted drafts on the lead.')"
    action="confirmDraftAction"
    :confirm-label="match ($draftAction) {
        'archive' => __('Archive'),
        'delete' => __('Delete'),
        default => __('Duplicate'),
    }"
    :confirm-variant="$draftAction === 'delete' ? 'danger' : 'primary'"
    confirm-test="confirm-draft-action"
    error="draftAction"
/>
