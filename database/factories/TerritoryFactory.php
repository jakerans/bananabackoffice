<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\Territory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Territory> */
class TerritoryFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return ['location_id' => Location::factory(), 'name' => fake()->unique()->city()];
    }
}
