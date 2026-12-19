<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('customer_id')->nullable()->constrained();
            $table->foreignId('seller_id')->constrained('users');
            $table->string('status', 20);
            $table->string('number', 30)->nullable()->unique();
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('discount')->default(0);
            $table->unsignedInteger('total');
            $table->foreignId('discount_by')->nullable()->constrained('users');
            $table->unsignedInteger('warranty_days')->default(0);
            $table->foreignId('validated_by')->nullable()->constrained('users');
            $table->timestamp('validated_at')->nullable();
            $table->foreignId('refused_by')->nullable()->constrained('users');
            $table->timestamp('refused_at')->nullable();
            $table->string('refusal_note', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('abandoned_by')->nullable()->constrained('users');
            $table->timestamp('abandoned_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 255)->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();
            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
