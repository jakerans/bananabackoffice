<?php

namespace App\Support\Projects;

use App\Models\EstimateArea;
use App\Models\EstimateOption;
use App\Models\EstimateSurface;
use App\Models\PaintProduct;
use App\Models\PriceBook;
use App\Models\Project;

/**
 * What a job's colors are picked from (docs/slice-44-colors-plan.md;
 * decision 242): the rooms and surfaces of the estimate option the customer
 * signed, and the manufacturers and products of the price book it was
 * priced from.
 *
 * Lists to choose from, never the only choice: anything can still be typed.
 */
final readonly class ColorChoices
{
    /**
     * @param  list<array{name: string, surfaces: list<string>}>  $areas  The signed option's rooms, each with its work in the customer's words.
     * @param  array<string, list<string>>  $products  Product names, by manufacturer.
     */
    private function __construct(public array $areas, public array $products) {}

    public static function for(Project $project): self
    {
        $project->loadMissing(['proposal', 'location']);

        $optionId = $project->proposal->estimate_option_id;
        $option = $optionId === null ? null : EstimateOption::query()->with(['estimate', 'areas.surfaces'])->find($optionId);

        $areas = $option === null ? [] : array_values($option->areas
            ->reject(fn (EstimateArea $area): bool => $option->closets_out && $area->is_closet)
            ->map(fn (EstimateArea $area): array => [
                'name' => $area->name,
                'surfaces' => array_values($area->surfaces->map(fn (EstimateSurface $surface): string => $surface->rateSnapshot()->customerName())->unique()->all()),
            ])
            ->all());

        $bookId = $option?->estimate->price_book_id ?? PriceBook::forLocation($project->location)?->id;
        $products = [];

        foreach ($bookId === null ? [] : PaintProduct::query()->where('price_book_id', $bookId)->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get() as $paint) {
            if (filled($paint->manufacturer)) {
                $products[(string) $paint->manufacturer][] = $paint->name;
            }
        }

        ksort($products);

        return new self($areas, $products);
    }

    /**
     * @return list<string>
     */
    public function manufacturers(): array
    {
        return array_keys($this->products);
    }

    /**
     * Every surface named in the rooms given, or in all of them.
     *
     * @param  list<string>  $areaNames
     * @return list<string>
     */
    public function surfaces(array $areaNames = []): array
    {
        $surfaces = [];

        foreach ($this->areas as $area) {
            if ($areaNames === [] || in_array($area['name'], $areaNames, true)) {
                $surfaces = [...$surfaces, ...$area['surfaces']];
            }
        }

        return array_values(array_unique($surfaces));
    }
}
