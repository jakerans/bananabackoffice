<?php

namespace Database\Seeders;

use App\Models\MonthlyClose;
use App\Support\Compensation\PayPeriods;
use Illuminate\Database\Seeder;

class MonthlyCloseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing') && ! MonthlyClose::query()->where('month', PayPeriods::previous(PayPeriods::now()))->exists()) {
            MonthlyClose::factory()->create();
        }
    }
}
