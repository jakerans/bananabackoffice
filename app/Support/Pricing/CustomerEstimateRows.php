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

            $description = $details = [];
            $hasBaseWork = $area->surfaces->contains('scope_status', 'included');
            $cents = 0;
            foreach ($area->surfaces as $position => $surface) {
                if ($surface->scope_status === 'archived') {
                    continue;
                }

                $amount = $priced->areas[$index]->surfaces[$position]->totalCents();
                $label = $surface->homeownerLabel($priced->areas[$index]->surfaces[$position]);
                if ($area->scope_status === 'included' && $surface->scope_status !== 'included') {
                    $rows[$surface->scope_status][] = [
                        'key' => $surface->scopeKey(), 'title' => $area->name,
                        'description' => self::description([$label], [$surface->viewDescription(true, forCustomer: true)],
                            $hasBaseWork ? null : $area->description, $hasBaseWork ? null : $area->client_note),
                        'cents' => $amount,
                    ];

                    continue;
                }

                $description[] = $label;
                $details[] = $surface->viewDescription(false, forCustomer: true);
                $cents += $amount;
            }

            if ($description !== [] || $area->surfaces->isEmpty()) {
                $rows[$area->scope_status][] = [
                    'key' => $area->scopeKey(), 'title' => $area->name,
                    'description' => self::description($description, $details, $area->description, $area->client_note),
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
                'description' => $item->homeownerDescription(), 'cents' => $priced->lineItems[$index]->priceCents,
            ];
        }

        return $rows;
    }

    /**
     * Preserve the compact label list until a substrate has its own description.
     *
     * @param  list<string>  $labels
     * @param  list<?string>  $details
     */
    private static function description(array $labels, array $details, ?string $room, ?string $note): string
    {
        if (! array_filter($details, filled(...))) {
            return EstimateText::withLabel(implode(', ', array_filter($labels, filled(...))), $room, $note);
        }

        $parts = [];
        foreach ($labels as $index => $label) {
            if (filled($label)) {
                $parts[] = e($label);
                $parts[] = EstimateText::html($details[$index])->toHtml();
            }
        }
        $parts[] = EstimateText::html($room)->toHtml();
        $parts[] = EstimateText::html($note)->toHtml();

        return EstimateText::PREFIX.implode('<br>', array_filter($parts, filled(...)));
    }
}
