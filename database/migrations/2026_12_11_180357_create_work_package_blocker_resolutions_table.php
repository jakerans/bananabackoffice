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
        if (Schema::hasTable('work_package_blocker_resolutions')) {
            return;
        }

        Schema::create('work_package_blocker_resolutions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('daily_update_id')->unique()->constrained('work_package_daily_updates')->restrictOnDelete();
            $table->timestamp('resolved_at');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('resolved_by_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('work_package_blocker_resolutions');
    }
};
