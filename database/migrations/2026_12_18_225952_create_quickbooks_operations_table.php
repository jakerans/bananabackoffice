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
        Schema::create('quickbooks_operations', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 32);
            $table->char('request_id', 48)->unique();
            $table->char('realm_hash', 64);
            $table->char('payload_hash', 64);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->char('recipient_hash', 64)->nullable();
            $table->string('remote_id', 64)->nullable();
            $table->string('outcome', 24);
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamps();
            $table->index(['kind', 'outcome']);
        });

        Schema::table('project_invoices', function (Blueprint $table): void {
            $table->foreignId('quickbooks_delivery_attempt_id')->nullable()->constrained('quickbooks_operations')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('project_invoices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('quickbooks_delivery_attempt_id');
        });

        Schema::dropIfExists('quickbooks_operations');
    }
};
