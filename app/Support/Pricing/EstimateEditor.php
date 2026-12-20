<?php

namespace App\Support\Pricing;

use App\Models\EstimateArea;
use App\Models\EstimateLineItem;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;

/**
 * Preserve the engine's positional prices when regrouping work for the editor.
 *
 * @phpstan-type WorkRow array{part: EstimateArea|EstimateSurface|EstimateLineItem, name: string, cents: int, area: ?EstimateArea, surfaces: list<array{part: EstimateSurface, price: PricedSurface}>, excluded: bool}
 */
final class EstimateEditor
{
    /** @return array<string, array<string, list<WorkRow>>> */
    public static function sections(EstimateOption $option, PricedEstimate $priced, bool $bySubstrate): array
    {
        $sections = ['included' => [], 'added' => [], 'optional' => [], 'archived' => []];
        foreach ($option->areas as $index => $area) {
            $figures = $priced->areas[$index];
            $excluded = $area->is_closet && $option->closets_out;
            $contents = [];
            $cents = 0;
            foreach ($area->surfaces as $position => $surface) {
                $price = $figures->surfaces[$position];
                $entry = ['part' => $surface, 'price' => $price];
                if ($area->scope_status === 'archived' && $surface->scope_status === 'archived') {
                    continue;
                }
                if ($area->scope_status !== 'archived'
                    && ($surface->scope_status !== 'included' || ($bySubstrate && $area->scope_status === 'included'))) {
                    $name = $surface->rateSnapshot()->customerName();
                    $sections[$surface->scope_status][$bySubstrate ? $name : ''][] = [
                        'part' => $surface, 'name' => $area->name, 'cents' => $price->totalCents(),
                        'area' => $area, 'surfaces' => [$entry], 'excluded' => $excluded,
                    ];

                    continue;
                }
                $contents[] = $entry;
                $cents += $price->totalCents();
            }
            if ($bySubstrate && $area->scope_status === 'included' && $area->surfaces->contains('scope_status', 'included')) {
                continue;
            }
            $sections[$area->scope_status][$bySubstrate ? __('Areas') : ''][] = [
                'part' => $area, 'name' => $area->name, 'cents' => $cents,
                'area' => $area, 'surfaces' => $contents, 'excluded' => $excluded,
            ];
        }
        foreach ($option->lineItems as $position => $item) {
            $sections[$item->scope_status][$bySubstrate ? __('Line items') : ''][] = [
                'part' => $item, 'name' => $item->name, 'cents' => $priced->lineItems[$position]->priceCents,
                'area' => null, 'surfaces' => [], 'excluded' => $item->is_closet && $option->closets_out,
            ];
        }

        return $sections;
    }
}
