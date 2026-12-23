<?php

use App\Support\SupplierBackfill;
use Illuminate\Database\Migrations\Migration;

/** Arrivages et paiements de l'étape 5 repris dans les comptes fournisseurs. */
return new class extends Migration
{
    public function up(): void
    {
        SupplierBackfill::run();
    }

    public function down(): void
    {
        SupplierBackfill::revert();
    }
};
