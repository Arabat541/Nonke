<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Écrans lents au test de charge de l'étape 10 : soldes de caisse (lus à chaque encaissement) et journal toutes boutiques. */
    public function up(): void
    {
        // Couvre toute la requête des soldes : MySQL additionne sans ouvrir la table.
        Schema::table('cash_movements', fn (Blueprint $table) => $table->index(['shop_id', 'place', 'method', 'network', 'amount'], 'cash_movements_balance_index'));
        Schema::table('activity_log', fn (Blueprint $table) => $table->index('created_at'));
    }

    public function down(): void
    {
        Schema::table('cash_movements', fn (Blueprint $table) => $table->dropIndex('cash_movements_balance_index'));
        Schema::table('activity_log', fn (Blueprint $table) => $table->dropIndex(['created_at']));
    }
};
