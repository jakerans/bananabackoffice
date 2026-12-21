<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_templates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained();
            $table->foreignId('price_book_id')->constrained();
            $table->string('estimate_type', 40);
            $table->string('name', 150);
            $table->json('scope');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['location_id', 'price_book_id', 'estimate_type', 'name'], 'estimate_template_name_unique');
        });

        Schema::table('estimate_options', function (Blueprint $table): void {
            $table->foreignId('estimate_template_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('estimate_areas', function (Blueprint $table): void {
            $table->text('description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('estimate_areas', function (Blueprint $table): void {
            $table->dropColumn('description');
        });

        Schema::table('estimate_options', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('estimate_template_id');
        });

        Schema::dropIfExists('estimate_templates');
    }
};
