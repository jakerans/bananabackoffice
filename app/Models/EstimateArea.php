<?php

namespace App\Models;

use App\Enums\AreaShape;
use App\Support\Pricing\AreaInput;
use App\Support\Pricing\EstimateText;
use App\Support\Pricing\PricedArea;
use App\Support\Pricing\SurfaceInput;
use Database\Factories\EstimateAreaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A room or a surface in an estimate's option, with its measurements in feet
 * (docs/slice-31-estimating-plan.md, step 31c).
 *
 * @property int $id
 * @property string $scope_status
 * @property int $estimate_option_id
 * @property int|null $area_template_id
 * @property string $name
 * @property string|null $description
 * @property string|null $client_note
 * @property string|null $crew_note
 * @property AreaShape $shape
 * @property string $width
 * @property string $length
 * @property string $height
 * @property bool $is_closet A closet: taken out of the option's price and put back with its other closets (slice 40b).
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EstimateOption $option
 */
class EstimateArea extends Model
{
    /** @use HasFactory<EstimateAreaFactory> */
    use HasFactory;

    public function scopeKey(): string
    {
        return 'area:'.$this->id;
    }

    public function isIncluded(): bool
    {
        return in_array($this->scope_status, ['included', 'added'], true);
    }

    /** The work as shown to the homeowner and kept with the signed agreement. */
    public function includedWork(bool $forHomeowner = false, ?PricedArea $priced = null): string
    {
        return $this->workDescription($forHomeowner, $priced, false);
    }

    /** A projection of the signed wording without prices and crew-hidden quantities. */
    public function crewAgreementWork(?PricedArea $priced): string
    {
        return $this->workDescription(true, $priced, true);
    }

    private function workDescription(bool $forHomeowner, ?PricedArea $priced, bool $forCrew): string
    {
        $surfaces = $this->surfaces->filter->isIncluded()->map(function (EstimateSurface $surface, int $index) use ($forHomeowner, $priced, $forCrew): string {
            $label = $forHomeowner
                ? $surface->homeownerLabel($priced?->surfaces[$index] ?? null, $forCrew)
                : $surface->withCoats($surface->rateSnapshot()->customerName());
            $separate = $this->scope_status === 'included' && $surface->scope_status === 'added';
            $description = $surface->viewDescription($separate, forCustomer: $forHomeowner);

            return filled($description) ? $label."\n".EstimateText::plain($description) : $label;
        })->filter(filled(...));

        $work = $surfaces->isEmpty() ? $this->name : $this->name.': '.$surfaces->implode(', ');

        if (filled($this->description)) {
            $work .= ' — '.EstimateText::plain($this->description);
        }

        return filled($this->client_note) ? $work."\n".EstimateText::plain($this->client_note) : $work;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'shape' => AreaShape::class,
            'width' => 'decimal:2',
            'length' => 'decimal:2',
            'height' => 'decimal:2',
            'sort_order' => 'integer',
            'is_closet' => 'boolean',
        ];
    }

    /**
     * @param  bool  $leftOut  Keep the work priced without including it in the quote.
     */
    public function toInput(bool $leftOut = false): AreaInput
    {
        return new AreaInput(
            isOptional: $leftOut,
            isArchived: $this->scope_status === 'archived',
            name: $this->name,
            description: $this->description,
            shape: $this->shape,
            width: $this->width,
            length: $this->length,
            height: $this->height,
            surfaces: array_values($this->surfaces->map(fn (EstimateSurface $surface): SurfaceInput => $surface->toInput())->all()),
        );
    }

    /**
     * @return BelongsTo<EstimateOption, $this>
     */
    public function option(): BelongsTo
    {
        return $this->belongsTo(EstimateOption::class, 'estimate_option_id');
    }

    /**
     * @return HasMany<EstimateSurface, $this>
     */
    public function surfaces(): HasMany
    {
        return $this->hasMany(EstimateSurface::class)->orderBy('sort_order')->orderBy('id');
    }
}
