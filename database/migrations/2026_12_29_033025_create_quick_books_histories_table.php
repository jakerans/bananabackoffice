<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quick_books_histories', function (Blueprint $table): void {
            $table->id();
            $table->char('identity', 64)->unique();
            $table->string('source', 48);
            $table->string('kind', 16);
            $table->date('posted_on');
            $table->bigInteger('amount_cents')->index();
            $table->longText('original');
            $table->foreignId('imported_by')->constrained('users')->restrictOnDelete();
            $table->string('classification', 32)->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->longText('reviews')->nullable();
            $table->timestamps();
            $table->index(['classification', 'posted_on']);
            $table->index(['kind', 'posted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_books_histories');
    }
};
