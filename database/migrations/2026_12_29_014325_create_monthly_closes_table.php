<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_closes', function (Blueprint $table): void {
            $table->id();
            $table->char('month', 7)->unique();
            $table->unsignedInteger('revision')->default(0);
            $table->longText('reviews')->nullable();
            $table->longText('snapshot')->nullable();
            $table->foreignId('locked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('locked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('monthly_close_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('monthly_close_id')->constrained()->restrictOnDelete();
            $table->char('month', 7)->index();
            $table->foreignId('location_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('purchase_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('payroll_allocation_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('monthly_close_adjustments');
        Schema::dropIfExists('monthly_closes');
    }
};
