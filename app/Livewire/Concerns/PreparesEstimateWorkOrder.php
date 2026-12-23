<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\SaveEstimateNote;
use App\Models\Estimate;
use App\Support\Pricing\PricedEstimate;
use App\Support\Projects\EstimateWorkOrder;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * @property string $tab
 * @property-read Estimate $estimate
 * @property-read PricedEstimate $priced
 */
trait PreparesEstimateWorkOrder
{
    #[Locked]
    public string $noteField = '';

    #[Locked]
    public ?string $originalNote = null;

    public string $noteText = '';

    #[Computed]
    public function draftWorkOrder(): EstimateWorkOrder
    {
        return EstimateWorkOrder::fromPricing($this->priced);
    }

    private function editingWorkOrderNote(): bool
    {
        return in_array($this->noteField, ['crew_note', 'product_description'], true);
    }

    /** Resolve the inline draft before another tab can reuse the same editor. */
    public function updatedPreparesEstimateWorkOrder(string $property): void
    {
        if ($property === 'tab' && $this->tab !== 'work-order' && $this->editingWorkOrderNote()) {
            try {
                $this->saveEstimateNote(app(SaveEstimateNote::class));
            } catch (ValidationException $exception) {
                $this->tab = 'work-order';

                throw $exception;
            }
        }
    }

    public function editEstimateNote(string $field): void
    {
        $ability = $field === 'crew_note' && $this->estimate->isSettled() ? 'updateSoldCrewNote' : 'update';
        $this->authorize($ability, $this->estimate);
        abort_unless(isset(SaveEstimateNote::FIELDS[$field]), 404);

        if ($this->editingWorkOrderNote() && $this->noteField !== $field) {
            $this->saveEstimateNote(app(SaveEstimateNote::class));
        }

        $this->resetValidation('noteText');
        $this->noteField = $field;
        $this->originalNote = $this->estimate->getAttribute($field);
        $this->noteText = (string) $this->originalNote;
    }

    public function cancelWorkOrderNote(string $field): void
    {
        if ($this->editingWorkOrderNote() && $this->noteField === $field) {
            $this->reset('noteField', 'originalNote', 'noteText');
            $this->resetValidation('noteText');
        }
    }

    public function saveEstimateNote(SaveEstimateNote $saveNote, ?string $expectedField = null): void
    {
        // A blur can arrive after another note has already been opened.
        if ($this->noteField === '' || ($expectedField !== null && $expectedField !== $this->noteField)) {
            return;
        }

        if ($this->noteText !== (string) $this->originalNote) {
            $saveNote->handle($this->estimate, $this->noteField, $this->noteText, $this->originalNote, $this->user());
            $this->changed(false);
        }

        if ($this->noteField === 'internal_notes') {
            $this->editEstimateNote('internal_notes');
            Flux::toast(variant: 'success', text: __('Estimator notes saved.'));

            return;
        }

        $this->cancelWorkOrderNote($this->noteField);
    }
}
