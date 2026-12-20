<?php

namespace App\Livewire\Concerns;

use App\Models\AreaTemplate;
use App\Models\LineItemTemplate;
use Illuminate\Database\Eloquent\Collection;

/**
 * @property-read bool $editable
 * @property-read Collection<int, AreaTemplate> $areaTemplates
 * @property-read Collection<int, LineItemTemplate> $lineItemTemplates
 */
trait StartsFromEstimateTemplate
{
    /**
     * Pre-fill the first editable row once. Measurements and prices must be
     * confirmed before the row can affect totals or flow into the work order.
     */
    private function startFromTemplate(): void
    {
        $starter = session()->pull('estimate_starter_'.$this->estimateId);

        if (! is_string($starter) || ! $this->editable) {
            return;
        }

        [$kind, $id] = explode(':', $starter, 2);

        if ($kind === 'area' && $this->areaTemplates->contains('id', (int) $id)) {
            $this->newArea();
            $this->areaForm['area_template_id'] = $id;
            $this->updatedAreaFormAreaTemplateId($id);
        } elseif ($kind === 'item' && $this->lineItemTemplates->contains('id', (int) $id)) {
            $this->newLineItem();
            $this->lineItemForm['line_item_template_id'] = $id;
            $this->updatedLineItemFormLineItemTemplateId($id);
        }
    }
}
