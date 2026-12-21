<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\ManageEstimateDraft;
use App\Models\Estimate;
use App\Models\EstimateOption;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * @property-read Estimate $estimate
 * @property-read EstimateOption $option
 */
trait ManagesEstimateDraft
{
    /** @var array{action: string, option: int, version: string}|null */
    #[Locked]
    public ?array $draftReview = null;

    #[Computed]
    public function canRemoveDraft(): bool
    {
        return ManageEstimateDraft::removable($this->estimate);
    }

    public function openDraftAction(string $action): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless(in_array($action, ['duplicate', 'archive', 'delete'], true), 404);
        abort_unless($action === 'duplicate' || $this->canRemoveDraft, 409);

        $this->resetValidation();
        $this->draftReview = [
            'action' => $action,
            'option' => $this->option->id,
            'version' => ManageEstimateDraft::version($this->estimate),
        ];
        Flux::modal('estimate-draft-action')->show();
    }

    public function confirmDraftAction(ManageEstimateDraft $drafts): void
    {
        $review = $this->draftReview;
        abort_unless($review !== null, 409);

        try {
            $copy = $drafts->handle($this->estimate, $review['action'], $review['option'], $review['version'], $this->visitId, $this->user());
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages(['draftAction' => $exception->getMessage()]);
        }

        $this->draftReview = null;
        if ($copy !== null) {
            $this->redirectRoute('leads.estimate', [
                'lead' => $this->leadId, 'estimate' => $copy->id, 'appointment' => $copy->appointment_id,
            ], navigate: true);

            return;
        }

        $this->redirect(route('leads.show', ['lead' => $this->leadId, 'appointment' => $this->visitId]).'#estimates', navigate: true);
    }
}
