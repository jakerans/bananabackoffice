<?php

namespace App\Support\Pricing;

use App\Models\EstimateOption;

final class CustomerEstimateRows
{
    /** @return array<string, list<array{key: string, title: string, description: string|null, cents: int}>> */
    public static function for(EstimateOption $option, PricedEstimate $priced): array
    {
        $rows = ['included' => [], 'added' => [], 'optional' => []];

        foreach ($option->areas as $index => $area) {
            if ($area->scope_status === 'archived' || ($option->closets_out && $area->is_closet)) {
                continue;
            }

            $description = [];
            $hasBaseWork = $area->surfaces->contains('scope_status', 'included');
            $cents = 0;
            foreach ($area->surfaces as $position => $surface) {
                if ($surface->scope_status === 'archived') {
                    continue;
                }

                $amount = $priced->areas[$index]->surfaces[$position]->totalCents();
                $label = $surface->homeownerLabel();
                if ($area->scope_status === 'included' && $surface->scope_status !== 'included') {
                    $rows[$surface->scope_status][] = [
                        'key' => $surface->scopeKey(), 'title' => $area->name,
                        'description' => $hasBaseWork ? $label : EstimateText::withLabel($label, $area->description, $area->client_note),
                        'cents' => $amount,
                    ];

                    continue;
                }

                $description[] = $label;
                $cents += $amount;
            }

            if ($description !== [] || $area->surfaces->isEmpty()) {
                $rows[$area->scope_status][] = [
                    'key' => $area->scopeKey(), 'title' => $area->name,
                    'description' => EstimateText::withLabel(implode(', ', $description), $area->description, $area->client_note),
                    'cents' => $cents,
                ];
            }
        }

        foreach ($option->lineItems as $index => $item) {
            if ($item->scope_status === 'archived' || ($option->closets_out && $item->is_closet)) {
                continue;
            }

            $rows[$item->scope_status][] = [
                'key' => $item->scopeKey(), 'title' => $item->name,
                'description' => $item->description, 'cents' => $priced->lineItems[$index]->priceCents,
            ];
        }

        return $rows;
    }
}
