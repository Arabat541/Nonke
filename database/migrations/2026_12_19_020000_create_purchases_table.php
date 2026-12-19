<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Arrivage : un achat fournisseur qui regroupe des appareils et des accessoires.
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('supplier', 120);
            $table->string('invoice_number', 60)->nullable();
            $table->date('purchased_on');
            $table->uuid('idempotency_key')->unique();
            $table->timestamps();
            $table->index(['shop_id', 'purchased_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchases');
    }
};
