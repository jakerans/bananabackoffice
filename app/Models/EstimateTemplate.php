<?php

namespace App\Models;

use App\Enums\EstimateType;
use Database\Factories\EstimateTemplateFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property int $location_id
 * @property int $price_book_id
 * @property EstimateType $estimate_type
 * @property string $name
 * @property array{areas: list<array<string, mixed>>, items: list<array<string, mixed>>, closets_out?: bool} $scope
 * @property int $revision
 * @property int|null $created_by
 */
class EstimateTemplate extends Model
{
    /** @use HasFactory<EstimateTemplateFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['estimate_type' => EstimateType::class, 'scope' => 'array', 'revision' => 'integer'];
    }

    /** @return Builder<self> */
    public static function forContext(int $locationId, ?int $priceBookId, EstimateType $type): Builder
    {
        return self::query()->where('location_id', $locationId)
            ->where('price_book_id', $priceBookId)->where('estimate_type', $type);
    }

    public function selection(): string
    {
        return 'estimate:'.$this->id.':'.$this->revision;
    }

    /**
     * Check every reference against the active catalog under the same locks
     * as the scope change. A retired product must never silently disappear.
     *
     * @return array{lines: array<int, LineItemTemplate>, products: array<int, PaintProduct>}
     */
    public function lockCatalog(): array
    {
        $areas = $this->scope['areas'];
        $surfaces = array_merge(...array_column($areas, 'surfaces'));
        $this->lockEntries(AreaTemplate::query(), array_column($areas, 'area_template_id'));
        $this->lockEntries(ProductionRate::query(), array_column($surfaces, 'production_rate_id'));
        $additional = array_merge(...array_column($surfaces, 'additional_products'));
        $materials = array_merge(...array_column($this->scope['items'], 'materials'));
        $products = $this->lockEntries(PaintProduct::query(), [
            ...array_column($surfaces, 'paint_product_id'),
            ...array_column($additional, 'paint_product_id'),
            ...array_column($materials, 'paint_product_id'),
        ]);

        return [
            'products' => $products,
            'lines' => $this->lockEntries(LineItemTemplate::query(), array_column($this->scope['items'], 'line_item_template_id')),
        ];
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  array<int, int|null>  $keys
     * @return array<int, T>
     */
    private function lockEntries(Builder $query, array $keys): array
    {
        $ids = array_unique(array_filter($keys));
        if ($ids === []) {
            return [];
        }

        $records = $query->where('price_book_id', $this->price_book_id)
            ->where('is_active', true)->whereJsonContains('estimate_types', $this->estimate_type->value)
            ->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

        if ($records->count() !== count($ids)) {
            throw ValidationException::withMessages(['template' => __('This template uses an area, rate, product or line item unavailable for this estimate. Update the template or choose another.')]);
        }

        return $records->keyBy('id')->all();
    }

    public static function lockSelection(Estimate $estimate, string $selection): self
    {
        $parts = explode(':', $selection);
        $template = self::forContext($estimate->location_id, $estimate->price_book_id, $estimate->estimate_type)
            ->lockForUpdate()->find((int) ($parts[1] ?? 0));

        if ($template === null || $template->selection() !== $selection) {
            throw ValidationException::withMessages(['template' => __('This template changed or is no longer available. Choose it again.')]);
        }

        return $template;
    }
}
