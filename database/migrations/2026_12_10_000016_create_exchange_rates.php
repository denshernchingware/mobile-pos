<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->string('base_currency', 3);
            $table->string('quote_currency', 3);
            $table->date('effective_date');
            $table->unsignedInteger('version');
            // Store the canonical decimal as text so SQLite cannot coerce it into binary floating point.
            $table->string('quote_per_base', 24);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('recorded_at');
            $table->unique(['base_currency', 'quote_currency', 'effective_date', 'version'], 'exchange_rates_pair_date_version_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
    }
};
