<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Transfert de stock entre deux boutiques : visible de la boutique d'envoi et de celle de destination.
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_shop_id')->constrained('shops');
            $table->foreignId('to_shop_id')->constrained('shops');
            $table->string('number', 20)->unique();
            $table->string('status', 20);
            $table->string('note', 500)->nullable();
            $table->foreignId('sent_by')->constrained('users');
            $table->timestamp('sent_at');
            $table->foreignId('received_by')->nullable()->constrained('users');
            $table->timestamp('received_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users');
            $table->timestamp('settled_at')->nullable();
            $table->string('settlement_note', 1000)->nullable();
            $table->uuid('idempotency_key')->unique();
            $table->timestamps();
            $table->index(['from_shop_id', 'status']);
            $table->index(['to_shop_id', 'status']);
            $table->index(['status', 'sent_at']);
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained();
            $table->morphs('item');
            $table->unsignedInteger('quantity_sent');
            $table->unsignedInteger('quantity_received')->nullable();
            $table->string('previous_status', 20)->nullable();
            $table->unsignedInteger('unit_cost')->default(0);
            $table->string('resolution', 20)->nullable();
            $table->timestamps();
        });

        // IMEI reçus en trop : information pour le patron, sans effet sur le stock.
        Schema::create('stock_transfer_extras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained();
            $table->string('imei', 15);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_extras');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
    }
};
