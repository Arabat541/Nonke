<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Historique des entrées et sorties de stock : on ajoute, on ne modifie ni ne supprime jamais.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->morphs('item');
            $table->string('type', 20);
            $table->integer('quantity');
            $table->unsignedInteger('unit_cost')->default(0);
            $table->string('reason', 255)->nullable();
            $table->nullableMorphs('document');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
