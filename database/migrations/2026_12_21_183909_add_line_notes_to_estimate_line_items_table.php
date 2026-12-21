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
        Schema::table('estimate_line_items', function (Blueprint $table): void {
            $table->text('client_note')->nullable();
            $table->text('crew_note')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('estimate_line_items', function (Blueprint $table): void {
            $table->dropColumn(['client_note', 'crew_note']);
        });
    }
};
