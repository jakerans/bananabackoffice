<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Estimates without a prepared homeowner presentation keep their existing options.
     */
    public function up(): void
    {
        Schema::table('estimates', function (Blueprint $table): void {
            $table->json('homeowner_presentation')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('estimates', function (Blueprint $table): void {
            $table->dropColumn('homeowner_presentation');
        });
    }
};
