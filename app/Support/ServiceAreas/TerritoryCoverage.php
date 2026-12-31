<?php

namespace App\Support\ServiceAreas;

use App\Models\Lead;
use App\Models\ProjectSize;
use App\Models\ServiceAreaPostalCode;
use App\Models\Territory;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** A ZIP match is a routing suggestion only. It never changes ownership. */
final readonly class TerritoryCoverage
{
    private function __construct(
        public string $label,
        public ?string $issue,
        public ?Territory $territory = null,
    ) {}

    public static function lookup(?string $zip, ?string $size, bool $painter = false): self
    {
        $code = PostalCode::normalize($zip);
        if ($code === null) {
            return new self(__('Check service area'), __('Enter the job ZIP code.'));
        }

        $matches = ServiceAreaPostalCode::query()->with(['location', 'territory'])
            ->where('postal_code', $code)->whereRelation('location', 'is_active', true)
            ->where(fn ($query) => $query->whereNull('territory_id')->orWhereHas('territory', fn ($area) => $area->where('is_active', true)))
            ->limit(2)->get();
        if ($matches->count() > 1) {
            return new self(__('Multiple locations'), __('Review overlapping coverage before booking.'));
        }
        $match = $matches->first();
        if ($match === null) {
            return new self(__('No matching area'), __('Confirm the ZIP or review coverage before booking.'));
        }
        $area = $match->territory;
        if ($area === null || $area->location_id !== $match->location_id) {
            return new self($match->location->name, __('Territory assignment needs review.'));
        }
        $label = $match->location->name.' · '.$area->name.' · '.($area->large_only ? __('Large jobs only') : __('Full service'));
        if ($area->large_only && ($size !== ProjectSize::LARGE || $painter)) {
            return new self($label, __('Only Large estimates qualify here. Painter for a Day is unavailable.'), $area);
        }

        return new self($label, null, $area);
    }

    public static function forLead(Lead $lead): self
    {
        $zip = $lead->property_id === null ? $lead->address_postal_code : $lead->property?->address_postal_code;
        $result = self::lookup($zip, $lead->projectSize?->key);
        if ($result->territory !== null && $result->territory->location_id !== $lead->location_id) {
            return new self($result->label, __('Review the lead’s location before booking.'), $result->territory);
        }

        return $result;
    }

    /** Existing locations without territories retain their location-based booking rules. */
    public static function forBooking(Lead $lead): ?self
    {
        if (! $lead->location?->territories()->exists()) {
            return null;
        }

        return self::forLead($lead);
    }

    public function requireSalesperson(User $salesperson): void
    {
        if ($this->issue !== null || ! $this->territory?->salespeople()->whereKey($salesperson->id)->exists()) {
            throw ValidationException::withMessages(['booking' => $this->issue ?? __('Choose a sales rep assigned to this territory.')]);
        }
    }
}
