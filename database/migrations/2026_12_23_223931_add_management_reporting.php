<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('purchases', 'corporate')) {
            Schema::table('purchases', function (Blueprint $table): void {
                $table->boolean('corporate')->default(false);
                $table->index(['spent_on', 'corporate']);
            });
        }
        if (! Schema::hasTable('company_profit_and_losses')) {
            Schema::create('company_profit_and_losses', function (Blueprint $table): void {
                $table->char('realm_hash', 64);
                $table->char('month', 7);
                $table->primary(['realm_hash', 'month']);
                $table->bigInteger('income_cents');
                $table->bigInteger('cost_of_goods_cents');
                $table->bigInteger('expenses_cents');
                $table->bigInteger('net_operating_income_cents');
                $table->bigInteger('net_income_cents');
                $table->dateTime('read_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_profit_and_losses');
        Schema::table('purchases', function (Blueprint $table): void {
            $table->dropIndex(['spent_on', 'corporate']);
            $table->dropColumn('corporate');
        });
    }
};
