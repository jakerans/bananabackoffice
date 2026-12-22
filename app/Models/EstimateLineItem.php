<?php

namespace App\Models;

use App\Enums\LineItemPricing;
use App\Support\Pricing\EstimateText;
use App\Support\Pricing\LineItemInput;
use Database\Factories\EstimateLineItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A line of an estimate's option outside its areas, such as a trip charge
 * or color samples (docs/slice-31-estimating-plan.md, step 31c).
 *
 * @phpstan-type Material array{paint_product_id: int, name: string, quantity: string, unit_price_cents: int, color?: string}
 *
 * @property int $id
 * @property string $scope_status
 * @property int $estimate_option_id
 * @property int|null $line_item_template_id
 * @property string $name
 * @property string|null $description
 * @property string|null $client_note
 * @property string|null $crew_note
 * @property LineItemPricing $pricing
 * @property string|null $hours
 * @property int|null $price_cents
 * @property int|null $hourly_rate_cents Its own hourly rate, when priced by hours.
 * @property string|null $quantity
 * @property string|null $hours_each
 * @property int|null $price_each_cents
 * @property list<Material>|null $materials
 * @property bool $is_closet A closet priced as one item (slice 40b).
 * @property bool $hidden_on_work_order
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EstimateOption $option
 */
class EstimateLineItem extends Model
{
    /** @use HasFactory<EstimateLineItemFactory> */
    use HasFactory;

    public function scopeKey(): string
    {
        return 'item:'.$this->id;
    }

    public function isIncluded(): bool
    {
        return in_array($this->scope_status, ['included', 'added'], true);
    }

    public function homeownerDescription(): ?string
    {
        return filled($this->client_note) ? EstimateText::withLabel('', $this->description, $this->client_note) : $this->description;
    }

    /** @return Material */
    public static function materialSnapshot(PaintProduct $product, string $quantity, ?int $unitPriceCents = null): array
    {
        return [
            'paint_product_id' => $product->id,
            'name' => $product->name,
            'quantity' => $quantity,
            'unit_price_cents' => $unitPriceCents ?? $product->price_cents,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pricing' => LineItemPricing::class,
            'hours' => 'decimal:2',
            'price_cents' => 'integer',
            'hourly_rate_cents' => 'integer',
            'quantity' => 'decimal:2',
            'hours_each' => 'decimal:2',
            'price_each_cents' => 'integer',
            'materials' => 'array',
            'sort_order' => 'integer',
            'is_closet' => 'boolean',
            'hidden_on_work_order' => 'boolean',
        ];
    }

    /**
     * @param  bool  $leftOut  Keep the work priced without including it in the quote.
     */
    public function toInput(bool $leftOut = false): LineItemInput
    {
        $byQuantity = $this->pricing === LineItemPricing::Quantity;

        return new LineItemInput(
            name: $this->name,
            hours: match ($this->pricing) {
                LineItemPricing::Hours => $this->hours ?? '0',
                LineItemPricing::Price => $this->hours,
                LineItemPricing::Quantity => null,
            },
            priceCents: $this->pricing === LineItemPricing::Price ? ($this->price_cents ?? 0) : null,
            hourlyRateCents: $this->pricing === LineItemPricing::Hours ? $this->hourly_rate_cents : null,
            isOptional: $leftOut,
            quantity: $byQuantity ? ($this->quantity ?? '0') : null,
            hoursEach: $byQuantity ? ($this->hours_each ?? '0') : null,
            priceEachCents: $byQuantity ? ($this->price_each_cents ?? 0) : null,
            isArchived: $this->scope_status === 'archived',
            hiddenOnWorkOrder: $this->hidden_on_work_order ?? false,
            materials: $this->materials ?? [],
        );
    }

    /**
     * @return BelongsTo<LineItemTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(LineItemTemplate::class, 'line_item_template_id');
    }

    /**
     * @return BelongsTo<EstimateOption, $this>
     */
    public function option(): BelongsTo
    {
        return $this->belongsTo(EstimateOption::class, 'estimate_option_id');
    }
}
