<?php

namespace App\Models;

use App\Support\Attachments\EstimateMedia;
use Database\Factories\EstimateOptionFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * A complete quote with included work and selectable extras. Older estimates
 * may contain multiple separately priced alternatives.
 *
 * @property int $id
 * @property int $estimate_id
 * @property int|null $estimate_template_id
 * @property string $name
 * @property string|null $description For the customer.
 * @property int $sort_order
 * @property bool $closets_out Whether its closets are taken out of its price for now (slice 40b).
 * @property int $total_cents Its total as last priced, kept for lists.
 * @property string|null $quickbooks_estimate_id Its estimate in the Location's QuickBooks company (slice 38).
 * @property string|null $quickbooks_sync_token
 * @property int|null $quickbooks_tax_cents The tax QuickBooks worked out when it was last sent.
 * @property int|null $quickbooks_total_cents
 * @property Carbon|null $quickbooks_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Estimate $estimate
 */
class EstimateOption extends Model
{
    /** @use HasFactory<EstimateOptionFactory> */
    use HasFactory;

    /** @return array<string, EstimateArea|EstimateLineItem|EstimateSurface> */
    public function scopeRows(): array
    {
        $this->loadMissing(['areas.surfaces', 'lineItems']);
        $rows = [];
        foreach ($this->areas as $area) {
            $rows[$area->scopeKey()] = $area;
            foreach ($area->surfaces as $surface) {
                $rows[$surface->scopeKey()] = $surface;
            }
        }
        foreach ($this->lineItems as $item) {
            $rows[$item->scopeKey()] = $item;
        }

        return $rows;
    }

    /** Fingerprint the actual work and price, including edits within the same second. */
    public function scopeVersion(): string
    {
        return $this->scopeVersionWithMedia(EstimateMedia::version($this));
    }

    /** @param array<int, string> $media */
    public function scopeVersionWithMedia(array $media): string
    {
        $this->loadMissing(['estimate.discounts', 'estimate.location']);

        return hash('sha256', json_encode([
            $this->only(['id', 'name', 'description', 'total_cents', 'closets_out']),
            $this->estimate->only(['hourly_rate_cents', 'tax_percent', 'tax_name', 'deposit_percent', 'deposit_flat_cents', 'homeowner_presentation']),
            $this->estimate->location->deposit_percent,
            $this->estimate->discounts->map->getAttributes(),
            ...($this->estimate->draft_revision > 0 ? [$this->estimate->draft_revision] : []),
            ...($this->estimate->recipient_name !== null ? [$this->estimate->only(['recipient_contact_id', 'recipient_name', 'recipient_email'])] : []),
            $media,
            array_map(function (Model $row): array {
                $attributes = $row->getAttributes();
                // Keep existing emailed versions stable for newly introduced defaults.
                if ($row instanceof EstimateLineItem && empty($attributes['hidden_on_work_order'])) {
                    unset($attributes['hidden_on_work_order']);
                }
                if ($row instanceof EstimateLineItem && ! isset($attributes['materials'])) {
                    unset($attributes['materials']);
                }
                if ($row instanceof EstimateArea || $row instanceof EstimateLineItem) {
                    foreach (['client_note', 'crew_note'] as $note) {
                        if (! isset($attributes[$note])) {
                            unset($attributes[$note]);
                        }
                    }
                }

                return $attributes;
            }, $this->scopeRows()),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<string> */
    public function selectedExtras(): array
    {
        return array_keys(array_filter($this->extras(), fn (EstimateArea|EstimateLineItem|EstimateSurface $row): bool => $row->scope_status === 'added'));
    }

    /**
     * Change only the loaded rows. Saving always repeats this against the locked estimate.
     *
     * @param  array<mixed>  $selected
     */
    public function previewExtras(array $selected): void
    {
        $extras = $this->extras();
        $wanted = [];
        foreach ($selected as $key) {
            if (! is_string($key) || ! isset($extras[$key]) || isset($wanted[$key])) {
                throw ValidationException::withMessages(['selection' => __('This option is unavailable. Reload the estimate and review your choices.')]);
            }
            $wanted[$key] = true;
        }

        foreach ($extras as $key => $extra) {
            $extra->scope_status = isset($wanted[$key]) ? 'added' : 'optional';
        }
    }

    /** @return array<string, EstimateArea|EstimateLineItem|EstimateSurface> */
    private function extras(): array
    {
        $rows = $this->scopeRows();

        return array_filter($rows, function (EstimateArea|EstimateLineItem|EstimateSurface $row) use ($rows): bool {
            if (! in_array($row->scope_status, ['optional', 'added'], true)) {
                return false;
            }

            if ($row instanceof EstimateSurface) {
                $area = $rows['area:'.$row->estimate_area_id];

                return $area instanceof EstimateArea && $area->scope_status === 'included' && ! ($this->closets_out && $area->is_closet);
            }

            return ! ($this->closets_out && $row->is_closet);
        });
    }

    /** @return Collection<int, EstimateLineItem> */
    public function workOrderItems(): Collection
    {
        return $this->lineItems->filter(fn (EstimateLineItem $item): bool => $item->isIncluded()
            && ! $item->hidden_on_work_order && ! ($this->closets_out && $item->is_closet))->values();
    }

    /** @return Collection<int, EstimateArea> */
    public function includedAreas(): Collection
    {
        $this->loadMissing('areas.surfaces');

        return $this->areas->filter(fn (EstimateArea $area): bool => $area->isIncluded()
            && ! ($this->closets_out && $area->is_closet)
            && ($area->surfaces->isEmpty() || $area->surfaces->contains(fn (EstimateSurface $surface): bool => $surface->isIncluded()))
        )->values();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'closets_out' => 'boolean',
            'total_cents' => 'integer',
            'quickbooks_tax_cents' => 'integer',
            'quickbooks_total_cents' => 'integer',
            'quickbooks_synced_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Estimate, $this>
     */
    public function estimate(): BelongsTo
    {
        return $this->belongsTo(Estimate::class);
    }

    /**
     * @return HasMany<EstimateArea, $this>
     */
    public function areas(): HasMany
    {
        return $this->hasMany(EstimateArea::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return HasMany<EstimateLineItem, $this>
     */
    public function lineItems(): HasMany
    {
        return $this->hasMany(EstimateLineItem::class)->orderBy('sort_order')->orderBy('id');
    }
}
