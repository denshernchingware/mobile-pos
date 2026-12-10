<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('supplier_payment_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->foreignId('reverses_id')->nullable()->unique()->constrained('supplier_payment_entries');
            $t->date('business_date');
            $t->dateTime('occurred_at');
            $t->dateTime('recorded_at');
            $t->bigInteger('amount_delta_minor');
            $t->string('payment_source', 12);
            $t->string('description', 250);
            $t->uuid('submission_id')->unique();
            $t->char('request_hash', 64);
        });
        Schema::create('purchase_voids', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_id')->unique()->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->date('business_date');
            $t->dateTime('occurred_at');
            $t->dateTime('recorded_at');
            $t->string('reason', 250);
            $t->uuid('submission_id')->unique();
            $t->char('request_hash', 64);
        });
        Schema::table('purchases', fn (Blueprint $t) => $t->foreignId('replaces_purchase_id')->nullable()->unique()->constrained('purchases'));
    }
    public function down(): void
    {
        Schema::table('purchases', fn (Blueprint $t) => $t->dropConstrainedForeignId('replaces_purchase_id'));
        Schema::dropIfExists('purchase_voids');
        Schema::dropIfExists('supplier_payment_entries');
    }
};
