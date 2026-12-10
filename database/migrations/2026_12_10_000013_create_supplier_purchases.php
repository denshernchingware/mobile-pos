<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120)->unique();
            $t->foreignId('actor_id')->constrained('users');
            $t->timestamps();
        });
        Schema::create('purchases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('actor_id')->constrained('users');
            $t->string('reference', 100);
            $t->date('business_date');
            $t->dateTime('occurred_at');
            $t->dateTime('recorded_at');
            $t->unsignedBigInteger('total_minor');
            $t->uuid('submission_id')->unique();
            $t->char('request_hash', 64);
            $t->unique(['supplier_id', 'reference']);
        });
        Schema::create('purchase_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_id')->constrained();
            $t->foreignId('product_id')->constrained();
            $t->unsignedBigInteger('quantity');
            $t->unsignedBigInteger('unit_cost_minor');
            $t->unique(['purchase_id', 'product_id']);
        });
        Schema::table('stock_receipts', fn (Blueprint $t) => $t->foreignId('purchase_id')->nullable()->constrained());
    }

    public function down(): void
    {
        Schema::table('stock_receipts', fn (Blueprint $t) => $t->dropConstrainedForeignId('purchase_id'));
        Schema::dropIfExists('purchase_lines');
        Schema::dropIfExists('purchases');
        Schema::dropIfExists('suppliers');
    }
};
