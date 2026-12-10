<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opening_stock_entries', function (Blueprint $table): void {
            $table->string('cost_currency', 3)->nullable();
            $table->unsignedBigInteger('native_unit_cost_minor')->nullable();
            $table->unsignedBigInteger('native_total_minor')->nullable();
            $table->unsignedBigInteger('base_total_minor')->nullable();
            $table->json('exchange_rate_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('opening_stock_entries', fn (Blueprint $table) => $table->dropColumn([
            'cost_currency', 'native_unit_cost_minor', 'native_total_minor', 'base_total_minor', 'exchange_rate_snapshot',
        ]));
    }
};
