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
            $table->string('arrival_from', 5)->nullable();
            $table->string('arrival_until', 5)->nullable();
            $table->string('arrival_contact_name', 120)->nullable();
            $table->string('arrival_contact_phone', 50)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('work_packages', function (Blueprint $table): void {
            $table->dropColumn(['arrival_from', 'arrival_until', 'arrival_contact_name', 'arrival_contact_phone']);
        });
    }
};
