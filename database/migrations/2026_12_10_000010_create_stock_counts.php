<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->unsignedBigInteger('expected_quantity');
            $table->unsignedBigInteger('counted_quantity');
            $table->bigInteger('variance_quantity');
            $table->unsignedBigInteger('as_of_movement_id')->nullable();
            $table->timestamp('occurred_at');
            $table->date('business_date');
            $table->timestamp('recorded_at');
            $table->index(['product_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_counts');
    }
};
