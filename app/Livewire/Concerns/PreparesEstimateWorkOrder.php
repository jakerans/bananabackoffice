<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\SaveEstimateNote;
use App\Models\Estimate;
use App\Support\Pricing\PricedEstimate;
use App\Support\Projects\EstimateWorkOrder;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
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

    public function editEstimateNote(string $field): void
    {
        $this->authorize('update', $this->estimate);
        abort_unless(isset(SaveEstimateNote::FIELDS[$field]), 404);

        $this->resetValidation('noteText');
        $this->noteField = $field;
        $this->originalNote = $this->estimate->getAttribute($field);
        $this->noteText = (string) $this->originalNote;
        if ($field !== 'internal_notes') {
            Flux::modal('estimate-note-'.$field)->show();
        }
    }

    public function saveEstimateNote(SaveEstimateNote $saveNote): void
    {
        $saveNote->handle($this->estimate, $this->noteField, $this->noteText, $this->originalNote, $this->user());
        $this->changed(false);
        if ($this->noteField === 'internal_notes') {
            $this->editEstimateNote('internal_notes');
            Flux::toast(variant: 'success', text: __('Estimator notes saved.'));

            return;
        }

        Flux::modal('estimate-note-'.$this->noteField)->close();
        $this->reset('noteField', 'originalNote', 'noteText');
    }
}
