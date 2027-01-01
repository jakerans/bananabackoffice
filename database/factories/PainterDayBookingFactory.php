<?php

namespace Database\Factories;

use App\Models\Lead;
use App\Models\PainterDay;
use App\Models\PainterDayBooking;
use App\Models\Property;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PainterDayBooking>
 */
class PainterDayBookingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lead_id' => Lead::factory(),
            'property_id' => Property::factory(),
            'setter_id' => User::factory(),
            'painter_day_id' => PainterDay::factory(),
            'terms_hash' => hash('sha256', fake()->uuid()),
            'price_cents' => 80000,
            'deposit_cents' => 60000,
            'expires_at' => now()->addMinutes(5),
            'script_version' => 'day-v1',
            'priorities' => 'Bedroom walls',
            'paint' => 'owner',
        ];
    }
}
