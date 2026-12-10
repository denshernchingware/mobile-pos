<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('till_closes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('till_day_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->unsignedBigInteger('counted_amount_minor');
            $table->bigInteger('expected_amount_minor');
            $table->bigInteger('variance_minor');
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('till_closes');
    }
};
