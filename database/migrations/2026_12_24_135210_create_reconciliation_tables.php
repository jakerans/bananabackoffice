<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64)->unique();
            $table->string('kind', 20);
            $table->char('first_month', 7);
            $table->timestamps();
        });
        Schema::create('reconciliation_statements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('reconciliation_sources')->restrictOnDelete();
            $table->char('month', 7);
            $table->bigInteger('opening');
            $table->bigInteger('closing');
            $table->char('digest', 64);
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('imported_at');
            $table->boolean('current_version')->nullable();
            $table->unique(['source_id', 'month', 'current_version'], 'recon_current_month');
        });
        Schema::create('reconciliation_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('statement_id')->constrained('reconciliation_statements')->restrictOnDelete();
            $table->date('posted_on');
            $table->bigInteger('amount_cents');
            $table->text('details');
            $table->char('external_key', 64)->nullable()->unique();
            $table->string('status', 16)->default('open');
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->date('due_on');
            $table->foreignId('location_id')->nullable()->constrained()->restrictOnDelete();
            $table->boolean('corporate')->default(false);
            $table->text('evidence')->nullable();
            $table->string('match_key', 64)->nullable()->unique();
            $table->unsignedInteger('revision')->default(0);
            $table->index(['statement_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_entries');
        Schema::dropIfExists('reconciliation_statements');
        Schema::dropIfExists('reconciliation_sources');
    }
};
