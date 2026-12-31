<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('territories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->boolean('large_only')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['location_id', 'name']);
        });

        Schema::table('service_area_postal_codes', function (Blueprint $table): void {
            $table->foreignId('territory_id')->nullable()->constrained()->restrictOnDelete();
        });

        Schema::create('territory_user', function (Blueprint $table): void {
            $table->foreignId('territory_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role', 40);
            $table->primary(['territory_id', 'user_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('territory_user');
        Schema::table('service_area_postal_codes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('territory_id');
        });
        Schema::dropIfExists('territories');
    }
};
