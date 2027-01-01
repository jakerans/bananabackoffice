<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table): void {
            $table->unsignedInteger('painter_day_price_cents')->nullable();
            $table->unsignedSmallInteger('painter_hold_minutes')->default(5);
        });
        Schema::create('painter_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('territory_id')->constrained()->restrictOnDelete();
            $table->foreignId('subcontractor_id')->constrained()->restrictOnDelete();
            $table->date('work_date');
            $table->boolean('available')->default(true);
            $table->timestamps();
            $table->unique(['subcontractor_id', 'work_date']);
            $table->index(['territory_id', 'work_date']);
        });
        Schema::create('painter_day_bookings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_id')->constrained()->restrictOnDelete();
            $table->foreignId('painter_day_id')->constrained()->restrictOnDelete();
            $table->foreignId('setter_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->string('terms_hash', 64);
            $table->string('script_version');
            $table->text('priorities');
            $table->string('paint');
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('deposit_cents');
            $table->timestamp('expires_at')->index();
            $table->string('method')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->string('realm_hash', 64)->nullable();
            $table->string('customer_ref')->nullable();
            $table->string('invoice_ref')->nullable();
            $table->string('invoice_number')->nullable();
            $table->timestamp('sms_attempted_at')->nullable();
            $table->timestamp('sms_accepted_at')->nullable();
            $table->string('receipt_hash', 64)->nullable()->unique();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('review_at')->nullable();
            $table->timestamps();
            $table->unique(['realm_hash', 'invoice_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('painter_day_bookings');
        Schema::dropIfExists('painter_days');
        Schema::table('locations', function (Blueprint $table): void {
            $table->dropColumn(['painter_day_price_cents', 'painter_hold_minutes']);
        });
    }
};
