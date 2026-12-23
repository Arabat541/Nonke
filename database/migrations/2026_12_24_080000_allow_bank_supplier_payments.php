<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Paiement fournisseur par banque (`source` = banque) : ni espèces ni mobile money, donc sans `method`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', fn (Blueprint $table) => $table->string('method', 20)->nullable()->change());
    }

    /** Échoue s'il existe un paiement par banque : l'ancien code ne saurait pas le lire. */
    public function down(): void
    {
        Schema::table('supplier_payments', fn (Blueprint $table) => $table->string('method', 20)->nullable(false)->change());
    }
};
