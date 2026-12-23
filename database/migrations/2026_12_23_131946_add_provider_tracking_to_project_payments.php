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
        Schema::table('project_payments', function (Blueprint $table) {
            $table->string('provider', 30)->nullable();
            $table->string('transaction_key', 64)->nullable()->unique();
            $table->string('outcome', 30)->nullable()->index();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('posting_missing_at')->nullable();
            $table->timestamp('reconciled_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('project_payments', function (Blueprint $table) {
            $table->dropUnique(['transaction_key']);
            $table->dropIndex(['outcome']);
            $table->dropColumn(['provider', 'transaction_key', 'outcome', 'settled_at', 'posting_missing_at', 'reconciled_at']);
        });
    }
};
