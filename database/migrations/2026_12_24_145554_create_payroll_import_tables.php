<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 20);
            $table->string('reference', 80);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->date('paid_on');
            $table->bigInteger('total_cents');
            $table->longText('breakdown');
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->boolean('active')->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestamps();
            $table->unique(['provider', 'reference', 'active']);
        });
        Schema::create('payroll_import_people', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_import_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->char('earned_month', 7);
            $table->char('variable_period', 7)->nullable();
            $table->index(['user_id', 'variable_period']);
        });
        Schema::create('payroll_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_import_id')->constrained()->restrictOnDelete();
            $table->char('earned_month', 7);
            $table->foreignId('location_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('amount_cents');
            $table->index(['earned_month', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_allocations');
        Schema::dropIfExists('payroll_import_people');
        Schema::dropIfExists('payroll_imports');
    }
};
