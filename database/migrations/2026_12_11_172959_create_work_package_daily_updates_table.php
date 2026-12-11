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
        if (Schema::hasTable('work_package_daily_updates')) {
            return;
        }

        Schema::create('work_package_daily_updates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_package_id')->constrained()->restrictOnDelete();
            $table->date('work_day');
            $table->text('work_done');
            $table->text('blocker')->nullable();
            $table->foreignId('photo_id')->nullable()->constrained('attachments')->restrictOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recorded_by_name');
            $table->timestamps();
            $table->index(['work_package_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('work_package_daily_updates');
    }
};
