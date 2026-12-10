<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table): void {
            $table->string('tender_currency', 3)->nullable();
            $table->unsignedBigInteger('native_tender_minor')->nullable();
            $table->json('exchange_rate_snapshot')->nullable();
        });
        Schema::table('operating_expenses', function (Blueprint $table): void {
            $table->string('payment_currency', 3)->nullable();
            $table->string('payment_channel', 20)->nullable();
            $table->unsignedBigInteger('native_amount_minor')->nullable();
            $table->json('exchange_rate_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('operating_expenses', fn (Blueprint $table) => $table->dropColumn(['payment_currency', 'payment_channel', 'native_amount_minor', 'exchange_rate_snapshot']));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn(['tender_currency', 'native_tender_minor', 'exchange_rate_snapshot']));
    }
};
