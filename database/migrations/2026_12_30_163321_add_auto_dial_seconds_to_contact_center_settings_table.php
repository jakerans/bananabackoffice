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
        Schema::table('contact_center_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('auto_dial_seconds')->default(3);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contact_center_settings', function (Blueprint $table) {
            $table->dropColumn('auto_dial_seconds');
        });
    }
};
