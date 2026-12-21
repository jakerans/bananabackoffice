<?php

namespace App\Models;

use App\Support\Money;
use App\Support\Pricing\EstimateText;
use App\Support\Pricing\PaintSnapshot;
use App\Support\Pricing\PricedSurface;
use App\Support\Pricing\RateSnapshot;
use App\Support\Pricing\SurfaceInput;
use Database\Factories\EstimateSurfaceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One piece of work in an estimate's area, priced by a production rate
 * (docs/slice-31-estimating-plan.md, step 31c). It keeps a copy of the rate
 * and the paint as they were when it was added or last repriced, so a later
 * change in the price book never changes it (decision 197, question 4).
 *
 * @phpstan-type ProductRow array{paint_product_id: ?int, paint: array<string, mixed>, color: ?string}
 *
 * @property int $id
 * @property string $scope_status
 * @property int $estimate_area_id
 * @property int|null $production_rate_id The rate it was copied from.
 * @property int|null $paint_product_id The paint it was copied from.
 * @property array<string, mixed> $rate RateSnapshot::toArray() plus optional substrate details.
 * @property array<string, mixed>|null $paint See PaintSnapshot::toArray().
 * @property int $coats
 * @property string $quantity
 * @property string|null $prep_hours
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EstimateArea $area
 */
class EstimateSurface extends Model
{
    /** @use HasFactory<EstimateSurfaceFactory> */
    use HasFactory;

    /** Preserve the customer view of estimates saved before these controls were available. */
    public const array VISIBILITY = [
        'hide_from_customer' => false,
        'hide_quantity_from_customer' => true,
        'hide_quantity_from_crew' => false,
        'show_product' => false,
        'show_coats' => true,
        'show_prep_hours' => false,
        'show_price' => false,
    ];

    /** @return array<string, bool> */
    public function visibility(): array
    {
        return ($this->rate['visibility'] ?? []) + self::VISIBILITY;
    }

    /** @return list<ProductRow> */
    public function productRows(): array
    {
        $primary = $this->paint;
        if ($primary === null) {
            return [];
        }

        $additional = $primary['additional'] ?? [];
        unset($primary['additional']);

        return [[
            'paint_product_id' => $this->paint_product_id,
            'paint' => $primary,
            'color' => $this->rate['details']['color'] ?? null,
        ], ...array_values($additional)];
    }

    /**
     * Retain the existing foreign key and single-paint snapshot format. Extra
     * products, like the primary product, keep the price and coverage reviewed.
     *
     * @param  list<ProductRow>  $rows
     * @return array{paint_product_id: ?int, paint: ?array<string, mixed>}
     */
    public static function productAttributes(array $rows): array
    {
        $primary = array_shift($rows);
        $paint = $primary['paint'] ?? null;
        if ($rows !== []) {
            $paint['additional'] = $rows;
        }

        return ['paint_product_id' => $primary['paint_product_id'] ?? null, 'paint' => $paint];
    }

    /** @return array<string, mixed> */
    public function editorSettings(): array
    {
        $hourly = $this->rate['custom_hourly_cents'] ?? null;

        return [
            'visibility' => $this->rateSnapshot()->usesCoats ? $this->visibility() : ['show_coats' => false] + $this->visibility(),
            'use_custom_hourly_rate' => $hourly !== null,
            'custom_hourly_rate' => $hourly === null ? '' : number_format($hourly / 100, 2, '.', ''),
            'additional_products' => array_map(fn (array $row): array => [
                'paint_product_id' => (string) $row['paint_product_id'],
                'color' => (string) $row['color'],
            ], array_slice($this->productRows(), 1)),
        ];
    }

    public function scopeKey(): string
    {
        return 'surface:'.$this->id;
    }

    public function isIncluded(): bool
    {
        return in_array($this->scope_status, ['included', 'added'], true);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate' => 'array',
            'paint' => 'array',
            'coats' => 'integer',
            'quantity' => 'decimal:2',
            'prep_hours' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function rateSnapshot(): RateSnapshot
    {
        $details = $this->rate['details'] ?? [];

        return RateSnapshot::fromArray([
            'hourly_rate_cents' => $this->rate['custom_hourly_cents'] ?? $this->rate['hourly_rate_cents'] ?? null,
            'name' => $details['internal_label'] ?? $this->rate['name'],
            'customer_label' => $details['client_label'] ?? $this->rate['customer_label'] ?? null,
        ] + $this->rate);
    }

    public function viewDescription(bool $bySubstrate, bool $forCustomer = false): ?string
    {
        if ($forCustomer && $this->visibility()['hide_from_customer']) {
            return null;
        }

        return $this->rate['details'][$bySubstrate ? 'substrate_description' : 'area_description'] ?? null;
    }

    /** @return array{internal_label: string, client_label: string, color: string, area_description: string, substrate_description: string, crew_note: string} */
    public function editorDetails(): array
    {
        $rate = $this->rateSnapshot();

        return [
            'internal_label' => $rate->name,
            'client_label' => (string) $rate->customerLabel,
            'color' => $this->rate['details']['color'] ?? '',
            'area_description' => $this->viewDescription(false) ?? '',
            'substrate_description' => $this->viewDescription(true) ?? '',
            'crew_note' => $this->rate['details']['crew_note'] ?? '',
        ];
    }

    /** Only included work contributes these private instructions to the work order. */
    public function crewInstructions(): ?string
    {
        $details = $this->rate['details'] ?? [];
        $colors = [];
        $products = $this->productRows();
        foreach ($products as $row) {
            if (filled($row['color'])) {
                $colors[] = (count($products) === 1 ? __('Color') : $row['paint']['name']).': '.$row['color'];
            }
        }

        return EstimateText::withLabel(implode(', ', $colors), $details['crew_note'] ?? null) ?: null;
    }

    /** Only explicit customer fields belong in the proposal or signed scope. */
    public function homeownerLabel(?PricedSurface $priced = null, bool $forCrew = false): string
    {
        $visibility = $this->visibility();
        if ($visibility['hide_from_customer']) {
            return '';
        }

        $rate = $this->rateSnapshot();
        $name = $rate->customerLabel ?: __('Painting');
        $parts = [$visibility['show_coats'] ? $this->withCoats($name) : $name];
        if ($priced && ! $visibility['hide_quantity_from_customer'] && (! $forCrew || ! $visibility['hide_quantity_from_crew'])) {
            $parts[] = rtrim(rtrim(number_format($priced->amount, 2), '0'), '.').' '.$rate->measure->unit();
        }
        if ($visibility['show_product']) {
            foreach ($this->productRows() as $product) {
                $parts[] = $product['paint']['name'];
            }
        }
        if ($priced && $visibility['show_prep_hours']) {
            $parts[] = __('Prep :hours hr', ['hours' => $priced->prepHours]);
        }
        if ($priced && ! $forCrew && $visibility['show_price']) {
            $parts[] = Money::format($priced->totalCents(), true);
        }

        return implode(' · ', $parts);
    }

    public function withCoats(string $label): string
    {
        $rate = $this->rateSnapshot();
        $coats = $rate->coatsFor($this->coats);

        return $rate->usesCoats ? __(':surface (:count :coats)', ['surface' => $label, 'count' => $coats, 'coats' => Str::plural('coat', $coats)]) : $label;
    }

    public function paintSnapshot(): ?PaintSnapshot
    {
        return $this->paint === null ? null : PaintSnapshot::fromArray($this->paint);
    }

    public function toInput(): SurfaceInput
    {
        return new SurfaceInput(
            rate: $this->rateSnapshot(),
            paint: $this->paintSnapshot(),
            additionalPaints: array_map(fn (array $row): PaintSnapshot => PaintSnapshot::fromArray($row['paint']), array_slice($this->productRows(), 1)),
            areaDescription: $this->viewDescription(false),
            substrateDescription: $this->viewDescription(true),
            hideQuantityFromCrew: $this->visibility()['hide_quantity_from_crew'],
            coats: $this->coats,
            quantity: $this->quantity,
            prepHours: $this->prep_hours,
            isOptional: ! $this->isIncluded(),
            isArchived: $this->scope_status === 'archived',
        );
    }

    /**
     * @return BelongsTo<EstimateArea, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(EstimateArea::class, 'estimate_area_id');
    }

    /**
     * @return BelongsTo<ProductionRate, $this>
     */
    public function productionRate(): BelongsTo
    {
        return $this->belongsTo(ProductionRate::class);
    }

    /**
     * @return BelongsTo<PaintProduct, $this>
     */
    public function paintProduct(): BelongsTo
    {
        return $this->belongsTo(PaintProduct::class);
    }
}
