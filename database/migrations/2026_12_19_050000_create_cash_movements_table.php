<?php

use App\Enums\CashMovementType;
use App\Enums\CashPlace;
use App\Enums\PaymentKind;
use App\Models\CashMovement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Registre de caisse, ajout seulement (comme payments et stock_movements) : une correction est une nouvelle ligne.
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->string('place', 10);
            $table->string('method', 20);
            $table->string('network', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->integer('amount');
            $table->string('type', 30);
            $table->string('reason', 255)->nullable();
            $table->nullableMorphs('source');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'place', 'id']);
            $table->index(['shop_id', 'created_at']);
        });

        // Reprise : chaque paiement déjà enregistré a été encaissé ou rendu au tiroir.
        // Par le modèle (jamais insert) ; hors requête, aucun utilisateur : le shop_id donné est gardé.
        DB::table('payments')->orderBy('id')->chunkById(500, function ($payments) {
            foreach ($payments as $payment) {
                $refund = $payment->kind === PaymentKind::Remboursement->value;

                CashMovement::create([
                    'shop_id' => $payment->shop_id,
                    'place' => CashPlace::Tiroir,
                    'method' => $payment->method,
                    'network' => $payment->network,
                    'reference' => $payment->reference,
                    'amount' => $refund ? -$payment->amount : $payment->amount,
                    'type' => $refund ? CashMovementType::Remboursement : CashMovementType::Vente,
                    'source_type' => 'payment',
                    'source_id' => $payment->id,
                    'user_id' => $payment->user_id,
                    'created_at' => $payment->created_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
    }
};
