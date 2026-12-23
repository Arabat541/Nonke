<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->unsignedBigInteger('total')->default(0)->after('purchased_on');
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            // Jeton d'un paiement saisi à l'écran : un double envoi ne crée qu'une ligne.
            $table->string('idempotency_key', 64)->nullable()->unique()->after('user_id');
        });

        // Reprise : total d'un arrivage existant = somme des mouvements d'achat de cet arrivage.
        DB::table('purchases')->orderBy('id')->each(function ($purchase) {
            $total = DB::table('stock_movements')
                ->where('document_type', 'purchase')->where('document_id', $purchase->id)->where('type', 'achat')
                ->sum(DB::raw('quantity * unit_cost'));

            DB::table('purchases')->where('id', $purchase->id)->update(['total' => (int) $total]);
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', fn (Blueprint $table) => $table->dropColumn('idempotency_key'));
        Schema::table('purchases', fn (Blueprint $table) => $table->dropColumn('total'));
    }
};
