<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // « remplacement_fournisseur » ne tient pas dans 20 caractères.
        Schema::table('stock_movements', fn (Blueprint $table) => $table->string('type', 30)->change());

        // Articles renvoyés à un fournisseur par une boutique (celle qui renvoie, pas toujours celle qui a acheté).
        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('supplier_id')->constrained();
            $table->string('number', 20)->unique();
            $table->string('status', 20);
            $table->string('reason', 255);
            $table->foreignId('sent_by')->constrained('users');
            $table->timestamp('sent_at');
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();
            $table->index(['shop_id', 'status', 'sent_at']);
            $table->index(['supplier_id', 'status']);
        });

        // Un appareil, ou une quantité d'un accessoire, avec la réponse du fournisseur (vide tant qu'on l'attend).
        Schema::create('supplier_return_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained();
            $table->foreignId('purchase_id')->constrained();
            $table->morphs('item');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('unit_cost');
            $table->unsignedInteger('stock_cost');
            $table->string('previous_status', 20)->nullable();
            $table->string('outcome', 20)->nullable();
            $table->unsignedBigInteger('credit_amount')->nullable();
            $table->foreignId('replacement_device_id')->nullable()->constrained('devices');
            $table->unsignedInteger('repair_fee')->nullable();
            $table->boolean('scrapped')->default(false);
            $table->foreignId('resolved_by')->nullable()->constrained('users');
            $table->timestamp('resolved_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // stock_movements.type reste à 30 : le réduire couperait un mouvement déjà écrit.
        Schema::dropIfExists('supplier_return_lines');
        Schema::dropIfExists('supplier_returns');
    }
};
