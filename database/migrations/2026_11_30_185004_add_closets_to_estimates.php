<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 40b (decision 240): a room or a line item of an estimate can be
 * marked as a closet, and an option's closets taken out of its price and
 * put back in one go.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estimate_areas', function (Blueprint $table) {
            $table->boolean('is_closet')->default(false);
        });

        Schema::table('estimate_line_items', function (Blueprint $table) {
            $table->boolean('is_closet')->default(false);
        });

        Schema::table('estimate_options', function (Blueprint $table) {
            $table->boolean('closets_out')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('estimate_options', function (Blueprint $table) {
            $table->dropColumn('closets_out');
        });

        Schema::table('estimate_line_items', function (Blueprint $table) {
            $table->dropColumn('is_closet');
        });

        Schema::table('estimate_areas', function (Blueprint $table) {
            $table->dropColumn('is_closet');
        });
    }
};
