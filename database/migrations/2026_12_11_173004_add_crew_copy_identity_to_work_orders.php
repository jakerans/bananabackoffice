<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->unsignedInteger('crew_copy_number')->default(0);
            $table->char('crew_copy_hash', 64)->nullable();
            $table->dateTime('crew_copy_issued_at')->nullable();
        });
        Schema::table('work_orders_sent', function (Blueprint $table): void {
            $table->unsignedInteger('crew_copy_number')->nullable();
            $table->char('arrival_hash', 64)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('work_orders_sent', function (Blueprint $table): void {
            $table->dropColumn(['crew_copy_number', 'arrival_hash']);
        });
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->dropColumn(['crew_copy_number', 'crew_copy_hash', 'crew_copy_issued_at']);
        });
    }
};
