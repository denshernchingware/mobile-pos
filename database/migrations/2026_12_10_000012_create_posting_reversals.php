<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('posting_reversals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('original_type', 24);
            $table->unsignedBigInteger('original_id');
            $table->unsignedBigInteger('replacement_id')->nullable();
            $table->uuid('submission_id')->unique();
            $table->char('request_hash', 64);
            $table->unsignedBigInteger('total_minor')->nullable();
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->string('reason', 500);
            $table->date('business_date')->index();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
            $table->unique(['original_type', 'original_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('posting_reversals');
    }
};
