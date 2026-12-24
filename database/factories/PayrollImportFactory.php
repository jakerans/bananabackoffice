<?php

namespace Database\Factories;

use App\Models\PayrollImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollImport>
 */
class PayrollImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['provider' => 'gusto', 'reference' => fake()->uuid(), 'starts_on' => today()->subDays(14), 'ends_on' => today()->subDay(), 'paid_on' => today(), 'total_cents' => 10000, 'approved_by' => User::factory(), 'active' => true, 'breakdown' => []];
    }
}
