<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('stock_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('stock_count_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->char('request_hash', 64);
            $table->string('kind', 24);
            $table->integer('quantity_delta');
            $table->bigInteger('value_delta_minor')->nullable();
            $table->string('reason', 500);
            $table->date('business_date')->index();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
        });
        Schema::create('cash_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('original_movement_id')->unique()->constrained('cash_movements')->restrictOnDelete();
            $table->foreignId('till_day_id')->constrained()->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->char('request_hash', 64);
            $table->bigInteger('amount_delta_minor');
            $table->string('reason', 500);
            $table->date('business_date')->index();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_corrections');
        Schema::dropIfExists('stock_adjustments');
    }
};
