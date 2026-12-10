<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('till_days', function (Blueprint $table): void {
            $table->bigInteger('opening_zwg_minor')->nullable();
        });
        Schema::table('cash_movements', function (Blueprint $table): void {
            $table->string('currency', 3)->default('USD');
            $table->bigInteger('native_amount_delta_minor')->nullable();
            $table->json('exchange_rate_snapshot')->nullable();
        });
        Schema::table('till_closes', function (Blueprint $table): void {
            $table->bigInteger('expected_zwg_minor')->nullable();
            $table->bigInteger('counted_zwg_minor')->nullable();
            $table->bigInteger('variance_zwg_minor')->nullable();
            $table->bigInteger('combined_base_variance_minor')->nullable();
            $table->json('exchange_rate_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('till_closes', fn (Blueprint $table) => $table->dropColumn(['expected_zwg_minor', 'counted_zwg_minor', 'variance_zwg_minor', 'combined_base_variance_minor', 'exchange_rate_snapshot']));
        Schema::table('cash_movements', fn (Blueprint $table) => $table->dropColumn(['currency', 'native_amount_delta_minor', 'exchange_rate_snapshot']));
        Schema::table('till_days', fn (Blueprint $table) => $table->dropColumn('opening_zwg_minor'));
    }
};
