<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\Purchase;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Purchase> */
class PurchaseFactory extends Factory
{
    public function definition(): array
    {
        return ['location_id' => Location::factory(), 'state' => 'review', 'vendor' => fake()->company(), 'kind' => 'office', 'amount_cents' => 1200, 'spent_on' => today(), 'method' => 'card', 'reference' => fake()->uuid()];
    }
}
