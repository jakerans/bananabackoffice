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
        Schema::create('estimate_emails', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('estimate_id')->constrained();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('to_address')->nullable();
            $table->string('outcome', 32)->nullable();
            $table->string('version', 64);
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();

            $table->index(['estimate_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('estimate_emails');
    }
};
