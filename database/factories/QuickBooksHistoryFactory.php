<?php

namespace Database\Factories;

use App\Models\QuickBooksHistory;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<QuickBooksHistory> */
class QuickBooksHistoryFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        $id = fake()->uuid();

        return ['identity' => hash('sha256', 'sample:expense:'.$id), 'source' => 'sample', 'kind' => 'expense', 'amount_cents' => 1250, 'posted_on' => today()->toDateString(), 'imported_by' => User::factory(), 'original' => ['id' => $id, 'amount_cents' => 1250, 'vendor' => 'Sample store', 'payment_account' => 'Sample card']];
    }
}
