<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $t): void {
            $t->string('invoice_currency', 3)->nullable();
            $t->unsignedBigInteger('native_total_minor')->nullable();
            $t->json('exchange_rate_snapshot')->nullable();
        });
        Schema::table('purchase_lines', function (Blueprint $t): void {
            $t->unsignedBigInteger('native_unit_cost_minor')->nullable();
            $t->unsignedBigInteger('native_total_minor')->nullable();
            $t->unsignedBigInteger('base_total_minor')->nullable();
        });
        Schema::table('supplier_payment_entries', function (Blueprint $t): void {
            $t->string('payment_currency', 3)->nullable();
            $t->string('payment_channel', 20)->nullable();
            $t->bigInteger('native_amount_delta_minor')->nullable();
            $t->bigInteger('base_amount_delta_minor')->nullable();
            $t->bigInteger('suggested_invoice_credit_minor')->nullable();
            $t->string('credit_reason', 250)->nullable();
            $t->json('exchange_rate_snapshot')->nullable();
        });
        Schema::table('stock_receipts', function (Blueprint $t): void {
            $t->string('cost_currency', 3)->nullable();
            $t->json('exchange_rate_snapshot')->nullable();
        });
        Schema::table('stock_receipt_lines', function (Blueprint $t): void {
            $t->unsignedBigInteger('native_unit_cost_minor')->nullable();
            $t->unsignedBigInteger('native_total_minor')->nullable();
            $t->unsignedBigInteger('base_total_minor')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stock_receipt_lines', fn (Blueprint $t) => $t->dropColumn(['native_unit_cost_minor', 'native_total_minor', 'base_total_minor']));
        Schema::table('stock_receipts', fn (Blueprint $t) => $t->dropColumn(['cost_currency', 'exchange_rate_snapshot']));
        Schema::table('supplier_payment_entries', fn (Blueprint $t) => $t->dropColumn(['payment_currency', 'payment_channel', 'native_amount_delta_minor', 'base_amount_delta_minor', 'suggested_invoice_credit_minor', 'credit_reason', 'exchange_rate_snapshot']));
        Schema::table('purchase_lines', fn (Blueprint $t) => $t->dropColumn(['native_unit_cost_minor', 'native_total_minor', 'base_total_minor']));
        Schema::table('purchases', fn (Blueprint $t) => $t->dropColumn(['invoice_currency', 'native_total_minor', 'exchange_rate_snapshot']));
    }
};
