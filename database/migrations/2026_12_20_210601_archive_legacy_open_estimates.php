<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retire pre-launch test quotes without converting alternatives to extras.
 * Leave signed agreements and settled sales history in their existing paths.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estimates', function (Blueprint $table): void {
            $table->dateTime('archived_at')->nullable();
        });

        $this->archiveExisting();
    }

    public function archiveExisting(): void
    {
        DB::table('estimates')->whereNull('archived_at')
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('proposals')
                ->whereColumn('proposals.estimate_id', 'estimates.id')
                ->whereIn('proposals.result', ['sold', 'lost']))
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('agreements')
                ->whereColumn('agreements.estimate_id', 'estimates.id'))
            ->update(['archived_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('estimates', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });
    }
};
