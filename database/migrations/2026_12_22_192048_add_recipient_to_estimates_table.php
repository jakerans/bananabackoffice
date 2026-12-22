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
            $table->foreignId('recipient_contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->string('recipient_name')->nullable();
            $table->string('recipient_email')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('estimates', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('recipient_contact_id');
            $table->dropColumn(['recipient_name', 'recipient_email']);
        });
    }
};
