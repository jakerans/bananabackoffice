<?php

namespace App\Support\Projects;

use App\Enums\AreaShape;
use App\Enums\RateMeasure;
use App\Support\Pricing\Decimal;
use App\Support\Pricing\PricedEstimate;

/**
 * Two views of the same included work. Use the pricing engine's inclusion
 * decisions so an omitted room never contributes materials or hours.
 *
 * @phpstan-type Row array{description?: ?string, label: string, rate: ?string, products: list<array{name: string, gallons: float}>, hours: float, prep: float, coats: ?int, detail: ?string}
 * @phpstan-type Card array{description?: ?string, title: string, dimensions: ?string, rows: list<Row>, breakdown?: array{prep: float, painting: float}, line?: bool}
 */
final readonly class EstimateWorkOrder
{
    /**
     * @param  list<Card>  $areas
     * @param  list<Card>  $substrates
     * @param  array<string, float>  $products
     * @param  array<string, float>  $dimensions
     */
    private function __construct(
        public array $areas,
        public array $substrates,
        public array $products,
        public array $dimensions,
        public float $hours,
    ) {}

    public static function fromPricing(PricedEstimate $priced): self
    {
        $areas = $substrates = $products = $dimensions = $quantities = [];
        $hours = 0.0;

        foreach ($priced->areas as $area) {
            $room = $area->input;
            $sides = $room->shape === AreaShape::Room
                ? [$room->width, $room->length, $room->height]
                : [$room->length, $room->height];
            $rows = $measurements = [];
            foreach ($area->surfaces as $surface) {
                if (! $surface->isCounted) {
                    continue;
                }

                $hours += $surface->hours + $surface->prepHours;
                $paints = [];
                foreach ($surface->products as $product) {
                    $name = $product['paint']->name;
                    $paints[] = ['name' => $name, 'gallons' => $product['gallons']];
                    if ($product['gallons'] > 0) {
                        $products[$name] = ($products[$name] ?? 0) + $product['gallons'];
                    }
                }

                $rate = $surface->input->rate;
                $measure = $rate->measure;
                if ($measure !== RateMeasure::Count && ! $surface->input->hideQuantityFromCrew) {
                    $measurements[$measure->value] = $surface->amount;
                }

                $details = [
                    'detail' => $surface->input->hideQuantityFromCrew ? null : self::quantity($surface->amount).' '.$rate->measure->unit(),
                    'products' => $paints,
                    'hours' => $surface->hours + $surface->prepHours,
                    'prep' => $surface->prepHours,
                    'coats' => $rate->usesCoats ? $surface->coats : null,
                ];

                $rows[] = [
                    'label' => $rate->customerName(),
                    'description' => $surface->input->areaDescription,
                    'rate' => $rate->customerName() === $rate->name ? null : $rate->name,
                    ...$details,
                ];
                $group = $measure->value.'-'.$rate->customerName();
                $substrates[$group] ??= [
                    'title' => $rate->customerName(), 'dimensions' => null, 'rows' => [],
                    'breakdown' => ['prep' => 0.0, 'painting' => 0.0],
                ];
                $substrates[$group]['breakdown']['prep'] += $surface->prepHours;
                $substrates[$group]['breakdown']['painting'] += $surface->hours;
                if (! $surface->input->hideQuantityFromCrew) {
                    $quantities[$group] = ($quantities[$group] ?? 0.0) + $surface->amount;
                    $substrates[$group]['dimensions'] = self::quantity($quantities[$group]).' '.$measure->unit();
                }
                $substrates[$group]['rows'][] = [
                    'label' => $room->name, 'rate' => $rate->customerName() === $rate->name ? null : $rate->name,
                    'description' => $surface->input->substrateDescription,
                    ...$details,
                ];
            }

            // Several rates can cover the same wall. Count each measurement once per area.
            foreach ($measurements as $measure => $amount) {
                $dimensions[$measure] = ($dimensions[$measure] ?? 0.0) + $amount;
            }

            if ($rows !== []) {
                $areas[] = [
                    'title' => $room->name,
                    'description' => $room->description,
                    'dimensions' => implode(' × ', array_map(fn (string $value): string => Decimal::plain($value).'′', $sides)),
                    'rows' => $rows,
                ];
            }
        }

        foreach ($priced->lineItems as $item) {
            if (! $item->isCounted || $item->input->hiddenOnWorkOrder) {
                continue;
            }

            $hours += $item->hours;
            $quantity = Decimal::plain($item->input->quantity);
            $paints = [];
            foreach ($item->input->materials as $material) {
                $name = $material['name'];
                if (filled($material['color'] ?? null)) {
                    $name .= ' ('.$material['color'].')';
                }
                $gallons = (float) $material['quantity'];
                $paints[] = ['name' => $name, 'gallons' => $gallons];
                if ($gallons > 0) {
                    $products[$name] = ($products[$name] ?? 0) + $gallons;
                }
            }

            $card = ['title' => $item->input->name, 'dimensions' => null, 'line' => true, 'rows' => [[
                'label' => $quantity === null ? __('Line item') : __('Quantity × :number', ['number' => $quantity]),
                'rate' => null,
                'products' => $paints,
                'hours' => $item->hours,
                'prep' => 0.0,
                'coats' => null,
                'detail' => null,
            ]]];
            $areas[] = $card;
            if ($paints !== []) {
                $substrates[] = $card;
            }
        }

        // Avoid ordering another can when fractional quantities add to a whole gallon.
        $products = array_map(fn (float $gallons): float => round($gallons, 10), $products);

        return new self($areas, array_values($substrates), $products, $dimensions, $hours);
    }

    public static function quantity(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
