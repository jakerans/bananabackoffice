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
        Schema::table('estimates', function (Blueprint $table): void {
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('proposals', function (Blueprint $table): void {
            $table->date('follow_up_on')->nullable()->index();
        });
        Schema::create('appointment_report_drafts', function (Blueprint $table): void {
            $table->foreignId('appointment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->longText('answers');
            $table->unsignedInteger('revision');
            $table->primary(['appointment_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('appointment_report_drafts');
        Schema::table('proposals', function (Blueprint $table): void {
            $table->dropIndex(['follow_up_on']);
            $table->dropColumn('follow_up_on');
        });
        Schema::table('estimates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('appointment_id');
        });
    }
};
