<?php

namespace Database\Factories;

use App\Enums\AgreementEmailOutcome;
use App\Models\Estimate;
use App\Models\EstimateEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EstimateEmail>
 */
class EstimateEmailFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'estimate_id' => Estimate::factory(),
            'to_address' => fake()->safeEmail(),
            'outcome' => AgreementEmailOutcome::Sent,
            'version' => fake()->sha256(),
        ];
    }
}
