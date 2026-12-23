<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('location_profit_and_losses', function (Blueprint $table): void {
            $table->boolean('stale_books')->default(false);
        });
        Schema::create('quickbooks_locations', function (Blueprint $table): void {
            $table->foreignId('location_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignId('owner_id')->constrained('locations')->restrictOnDelete();
            $table->string('realm_hash', 64);
            $table->string('department_id', 32);
            $table->string('department_name');
            $table->unique(['realm_hash', 'department_id']);
        });
        Schema::create('purchases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('project_cost_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('state', 32);
            $table->string('vendor', 120);
            $table->string('kind', 64);
            $table->unsignedBigInteger('amount_cents');
            $table->unsignedBigInteger('cap_cents')->nullable();
            $table->unsignedBigInteger('over_cents')->default(0);
            $table->string('method', 24)->nullable();
            $table->string('reference', 80)->nullable();
            $table->string('funding_label', 64)->nullable();
            $table->string('identity', 64)->nullable()->unique();
            $table->text('reason')->nullable();
            $table->date('spent_on')->nullable();
            $table->date('due_on')->nullable();
            $table->string('quickbooks_id', 64)->nullable();
            $table->string('realm_hash', 64)->nullable();
            $table->json('posting')->nullable();
            $table->unsignedBigInteger('balance_cents')->nullable();
            $table->timestamps();
            $table->unique(['realm_hash', 'method', 'quickbooks_id']);
            $table->index(['project_id', 'state']);
            $table->index(['location_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::table('location_profit_and_losses', function (Blueprint $table): void {
            $table->dropColumn('stale_books');
        });
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('quickbooks_locations');
    }
};
