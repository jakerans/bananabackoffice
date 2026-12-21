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
        return match ($this->pricing) {
            LineItemPricing::Hours => new LineItemInput($this->name, hours: $this->hours ?? '0', hourlyRateCents: $this->hourly_rate_cents, isOptional: $leftOut, isArchived: $this->scope_status === 'archived', hiddenOnWorkOrder: $this->hidden_on_work_order ?? false),
            LineItemPricing::Price => new LineItemInput($this->name, hours: $this->hours, priceCents: $this->price_cents ?? 0, isOptional: $leftOut, isArchived: $this->scope_status === 'archived', hiddenOnWorkOrder: $this->hidden_on_work_order ?? false),
            LineItemPricing::Quantity => new LineItemInput($this->name, quantity: $this->quantity ?? '0', hoursEach: $this->hours_each ?? '0', priceEachCents: $this->price_each_cents ?? 0, isOptional: $leftOut, isArchived: $this->scope_status === 'archived', hiddenOnWorkOrder: $this->hidden_on_work_order ?? false),
        };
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
