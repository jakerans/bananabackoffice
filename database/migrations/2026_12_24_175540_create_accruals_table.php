<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accruals', function (Blueprint $table): void {
            $table->id();
            $table->char('month', 7)->index();
            $table->string('kind', 24);
            $table->foreignId('location_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('reference', 100);
            $table->char('source_key', 64)->unique();
            $table->bigInteger('amount_cents');
            $table->text('evidence');
            $table->foreignId('approved_by')->constrained('users')->restrictOnDelete();
            $table->char('reversal_month', 7)->nullable()->index();
            $table->text('reversal_evidence')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('reversed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accruals');
    }
};
