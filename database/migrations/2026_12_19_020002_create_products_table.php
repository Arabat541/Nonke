<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ligne de stock d'un accessoire dans une boutique : quantité, seuil, coût moyen, prix de vente.
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('accessory_id')->constrained();
            $table->unsignedInteger('quantity')->default(0);
            $table->unsignedInteger('alert_threshold')->default(0);
            $table->unsignedInteger('average_cost')->default(0);
            $table->unsignedInteger('sale_price')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'accessory_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
