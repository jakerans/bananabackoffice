<?php

namespace Database\Factories;

use App\Models\ReconciliationSource;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReconciliationSource>
 */
class ReconciliationSourceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['name' => fake()->unique()->bothify('Operating ??##'), 'kind' => 'bank', 'first_month' => now()->subMonthNoOverflow()->format('Y-m')];
    }
}
