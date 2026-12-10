<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('operating_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('submission_id')->unique();
            $table->char('request_hash', 64);
            $table->string('category', 30);
            $table->unsignedBigInteger('amount_minor');
            $table->string('description', 250);
            $table->string('payment_source', 20);
            $table->timestamp('occurred_at');
            $table->date('business_date')->index();
            $table->timestamp('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operating_expenses');
    }
};
