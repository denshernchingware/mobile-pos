<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('shop_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->char('currency', 3)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->string('till_label', 100)->nullable();
            $table->timestamps();
        });

        DB::table('shop_settings')->insert(['id' => 1]);

        Schema::create('audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 80);
            $table->string('subject_id', 80);
            $table->date('business_date')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('recorded_at');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('reason', 500)->nullable();
            $table->index(['subject_type', 'subject_id']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('shop_settings');
    }
};
