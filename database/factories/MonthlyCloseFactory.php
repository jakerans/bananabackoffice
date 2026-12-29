<?php

namespace Database\Factories;

use App\Models\MonthlyClose;
use App\Support\Compensation\PayPeriods;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MonthlyClose> */
class MonthlyCloseFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return ['month' => PayPeriods::previous(PayPeriods::now())];
    }
}
