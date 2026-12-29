<?php

namespace Database\Seeders;

use App\Models\QuickBooksHistory;
use Illuminate\Database\Seeder;

class QuickBooksHistorySeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local', 'testing') && ! QuickBooksHistory::query()->exists()) {
            QuickBooksHistory::factory()->create();
        }
    }
}
