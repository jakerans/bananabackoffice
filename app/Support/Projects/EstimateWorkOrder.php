<?php

namespace App\Support\Projects;

use App\Enums\AreaShape;
use App\Support\Pricing\Decimal;
use App\Support\Pricing\PricedEstimate;

/**
 * Two views of the same included work. Use the pricing engine's inclusion
 * decisions so an omitted room never contributes materials or hours.
 *
 * @phpstan-type Row array{label: string, product: ?string, gallons: float, hours: float, prep: float, coats: ?int, detail: ?string}
 * @phpstan-type Card array{title: string, dimensions: ?string, rows: list<Row>}
 */
final readonly class EstimateWorkOrder
{
    /**
     * @param  list<Card>  $areas
     * @param  list<Card>  $substrates
     * @param  array<string, float>  $products
     */
    private function __construct(
        public array $areas,
        public array $substrates,
        public array $products,
        public float $hours,
    ) {}

    public static function fromPricing(PricedEstimate $priced): self
    {
        $areas = $substrates = $products = [];

        foreach ($priced->areas as $area) {
            $room = $area->input;
            $dimensions = $room->shape === AreaShape::Room
                ? [$room->width, $room->length, $room->height]
                : [$room->length, $room->height];
            $rows = [];
            foreach ($area->surfaces as $surface) {
                if (! $surface->isCounted) {
                    continue;
                }

                $paint = $surface->input->paint;
                if ($paint !== null && $surface->gallons > 0) {
                    $products[$paint->name] = ($products[$paint->name] ?? 0) + $surface->gallons;
                }

                $rate = $surface->input->rate;
                $details = [
                    'detail' => self::quantity($surface->amount).' '.$rate->measure->unit(),
                    'product' => $paint?->name,
                    'gallons' => $surface->gallons,
                    'hours' => $surface->hours + $surface->prepHours,
                    'prep' => $surface->prepHours,
                    'coats' => $rate->usesCoats ? $surface->coats : null,
                ];

                $rows[] = ['label' => $rate->name, ...$details];
                $substrates[$rate->name] ??= ['title' => $rate->name, 'dimensions' => null, 'rows' => []];
                $substrates[$rate->name]['rows'][] = ['label' => $room->name, ...$details];
            }

            if ($rows !== []) {
                $areas[] = [
                    'title' => $room->name,
                    'dimensions' => implode(' × ', array_map(fn (string $value): string => Decimal::plain($value).'′', $dimensions)),
                    'rows' => $rows,
                ];
            }
        }

        foreach ($priced->lineItems as $item) {
            if (! $item->isCounted) {
                continue;
            }

            $quantity = Decimal::plain($item->input->quantity);
            $areas[] = ['title' => $item->input->name, 'dimensions' => null, 'rows' => [[
                'label' => $quantity === null ? __('Line item') : __('Quantity × :number', ['number' => $quantity]),
                'product' => null,
                'gallons' => 0.0,
                'hours' => $item->hours,
                'prep' => 0.0,
                'coats' => null,
                'detail' => null,
            ]]];
        }

        return new self($areas, array_values($substrates), $products, $priced->hours + $priced->prepHours);
    }

    public static function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
