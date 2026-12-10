<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->char('request_hash', 64);
            $table->string('reference', 100);
            $table->string('supplier_reference', 100)->nullable();
            $table->timestamp('occurred_at');
            $table->date('business_date');
            $table->timestamp('recorded_at');
        });
        Schema::create('stock_receipt_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_cost_minor');
            $table->unique(['stock_receipt_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_receipt_lines');
        Schema::dropIfExists('stock_receipts');
    }
};
