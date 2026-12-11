<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Previously saved packages still use the handoff's exclusions.
     */
    public function up(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->boolean('scope_reviewed')->default(false);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->dropColumn('scope_reviewed');
        });
    }
};
