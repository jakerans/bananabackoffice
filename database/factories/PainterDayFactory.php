<?php

namespace Database\Factories;

use App\Models\PainterDay;
use App\Models\Subcontractor;
use App\Models\Territory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PainterDay>
 */
class PainterDayFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'territory_id' => Territory::factory(),
            'subcontractor_id' => Subcontractor::factory(),
            'work_date' => today()->addDay()->toDateString(),
            'available' => true,
        ];
    }
}
