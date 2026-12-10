<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('opening_stock_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_cost_minor')->nullable();
            $table->timestamp('occurred_at');
            $table->date('business_date');
            $table->timestamp('recorded_at');
        });

        Schema::create('inventory_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->integer('quantity_delta');
            $table->bigInteger('value_delta_minor')->nullable();
            $table->timestamp('occurred_at');
            $table->date('business_date');
            $table->timestamp('recorded_at');
            $table->unique(['source_type', 'source_id', 'product_id']);
            $table->index(['product_id', 'business_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('opening_stock_entries');
    }
};
