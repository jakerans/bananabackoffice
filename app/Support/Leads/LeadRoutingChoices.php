<?php

namespace App\Support\Leads;

use App\Models\Lead;
use App\Models\Location;
use App\Models\User;
use App\Support\Addresses\StructuredAddress;
use App\Support\ServiceAreas\ServiceAreaResolver;
use Illuminate\Database\Eloquent\Collection;

/** A service-area match may suggest a destination but never authorizes a transfer. */
final readonly class LeadRoutingChoices
{
    private function __construct(
        public ?Location $suggestion,
        public ?int $defaultId,
    ) {}

    /** @return Collection<int, Location> */
    public static function destinations(Lead $lead, User $viewer): Collection
    {
        return $viewer->authorizedLocations()
            ->filter(fn (Location $location): bool => $viewer->can('route', [$lead, $location]))
            ->values();
    }

    /** @param  Collection<int, Location>  $destinations */
    public static function for(Lead $lead, Collection $destinations, ServiceAreaResolver $areas): self
    {
        $address = StructuredAddress::ofLead($lead);
        $match = $address === null ? null : $areas->locationFor($address);

        $suggestion = $match !== null && $destinations->contains($match) ? $match : null;
        $default = $suggestion ?? ($destinations->count() === 1 ? $destinations->first() : null);

        return new self($suggestion, $default?->id);
    }
}
