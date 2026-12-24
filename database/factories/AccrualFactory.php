<?php

namespace Database\Factories;

use App\Models\Accrual;
use App\Models\User;
use App\Support\Compensation\PayPeriods;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Accrual> */
class AccrualFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        $reference = fake()->uuid();

        return ['month' => PayPeriods::previous(PayPeriods::now()), 'kind' => 'overhead', 'reference' => $reference,
            'source_key' => hash('sha256', 'corporate|'.$reference), 'amount_cents' => 12500, 'evidence' => 'Test service received, invoice pending', 'approved_by' => User::factory()];
    }
}
