<?php

namespace Database\Factories;

use App\Enums\EstimateType;
use App\Models\EstimateTemplate;
use App\Models\Location;
use App\Models\PriceBook;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EstimateTemplate>
 */
class EstimateTemplateFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(3, true),
            'location_id' => Location::factory(),
            'price_book_id' => PriceBook::factory(),
            'estimate_type' => EstimateType::ResidentialInterior,
            'created_by' => User::factory(),
            'scope' => ['areas' => [[
                'name' => 'Bedroom', 'shape' => 'room', 'width' => '10', 'length' => '10',
                'height' => '8', 'scope_status' => 'included', 'surfaces' => [],
            ]], 'items' => []],
        ];
    }
}
