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
        Schema::table('attachments', function (Blueprint $table): void {
            $table->text('estimate_title')->nullable();
            $table->text('estimate_description')->nullable();
            $table->unsignedInteger('estimate_caption_revision')->default(0);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table): void {
            $table->dropColumn(['estimate_title', 'estimate_description', 'estimate_caption_revision']);
        });
    }
};
