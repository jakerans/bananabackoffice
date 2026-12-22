<?php

namespace App\Livewire\Concerns;

use App\Actions\Estimates\ManageEstimateDraft;
use App\Models\Estimate;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait ManagesEstimateSelection
{
    /** @var array{action: string, items: array<int, array{lead: int, revision: int, version: string}>}|null */
    #[Locked]
    public ?array $bulkReview = null;

    public function dismissSelectionError(): void
    {
        $this->resetValidation('bulkAction');
    }

    /** @param array<mixed> $ids */
    public function reviewBulk(array $ids, string $action): void
    {
        $this->resetValidation('bulkAction');
        $this->bulkReview = null;
        $selected = $this->selectionOnPage($ids);
        $this->bulkReview = [
            'action' => $action,
            'items' => ManageEstimateDraft::reviewSelection($selected, $action, Auth::user()),
        ];
        Flux::modal('estimate-bulk-action')->show();
    }

    public function confirmBulk(ManageEstimateDraft $drafts): void
    {
        $review = $this->bulkReview ?? abort(409);
        unset($this->entries);
        $this->selectionOnPage(array_keys($review['items']));
        $open = $drafts->applySelection($this->leads(), $review['items'], $review['action'], Auth::user());

        $this->bulkReview = null;
        unset($this->entries, $this->estimators);
        if ($this->getPage() > 1 && $this->entries->isEmpty()) {
            $this->previousPage();
            unset($this->entries);
        }
        if ($open) {
            $this->redirectRoute('leads.estimate', [
                'lead' => $open->lead_id, 'estimate' => $open->id, 'appointment' => $open->appointment_id,
                ...$this->returnFilters(),
            ], navigate: true);

            return;
        }
        Flux::modal('estimate-bulk-action')->close();
        $this->dispatch('estimate-selection-cleared');
    }

    /**
     * @param  array<mixed>  $ids
     * @return Collection<int, Estimate>
     */
    private function selectionOnPage(array $ids): Collection
    {
        abort_unless(array_is_list($ids) && count($ids) >= 1 && count($ids) <= self::PER_PAGE, 422);
        $selected = [];
        foreach ($ids as $id) {
            abort_unless((is_int($id) || is_string($id)) && (int) $id > 0 && (string) (int) $id === (string) $id, 422);
            abort_if(in_array((int) $id, $selected, true), 422);
            $selected[] = (int) $id;
        }
        $drafts = new Collection;
        foreach ($this->entries as $entry) {
            if (in_array($entry['estimate']->id, $selected, true)) {
                $drafts->push($entry['estimate']);
            }
        }
        if (count($selected) !== $drafts->count()) {
            throw ValidationException::withMessages(['bulkAction' => __('The list changed. Review the selection again.')]);
        }

        return $drafts;
    }
}
