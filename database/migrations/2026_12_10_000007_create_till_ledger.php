<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('till_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('business_date')->unique();
            $table->unsignedBigInteger('opening_amount_minor');
            $table->uuid('submission_id')->unique();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
        });
        Schema::create('cash_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('till_day_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 30);
            $table->bigInteger('amount_delta_minor');
            $table->string('description', 250)->nullable();
            $table->string('source_type', 30)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->uuid('submission_id')->nullable()->unique();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
            $table->unique(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('till_days');
    }
};
