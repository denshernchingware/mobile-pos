<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales', fn (Blueprint $table) => $table->string('receipt_label', 150)->nullable());
        Schema::table('sale_lines', fn (Blueprint $table) => $table->string('product_label', 160)->nullable());
    }

    public function down(): void
    {
        Schema::table('sale_lines', fn (Blueprint $table) => $table->dropColumn('product_label'));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('receipt_label'));
    }
};
