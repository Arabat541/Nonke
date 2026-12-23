<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nullable pour la reprise des factures existantes ; le code remplit toujours ces colonnes.
        Schema::table('purchases', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('supplier')->constrained();
            $table->date('due_on')->nullable()->after('purchased_on');
            $table->unsignedSmallInteger('warranty_days')->default(0)->after('due_on');
            $table->index(['shop_id', 'supplier_id']);
            $table->index(['shop_id', 'due_on']);
        });

        // Facture du dernier achat de l'appareil ; vide pour un troc.
        Schema::table('devices', function (Blueprint $table) {
            $table->foreignId('purchase_id')->nullable()->constrained();
        });

        // Paiements au fournisseur, leurs annulations et les avoirs remboursés. Ajout seul.
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('supplier_id')->constrained();
            $table->string('kind', 30);
            $table->string('source', 20);
            $table->string('method', 20);
            $table->string('network', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->unsignedBigInteger('amount');
            $table->date('paid_on');
            $table->string('note', 255)->nullable();
            $table->foreignId('cancels_id')->nullable()->unique()->constrained('supplier_payments');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'supplier_id']);
        });

        // Grand livre des comptes (un fournisseur dans une boutique) : + la boutique doit plus, − elle doit moins. Ajout seul.
        Schema::create('supplier_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('purchase_id')->nullable()->constrained();
            $table->string('type', 30);
            $table->bigInteger('amount');
            $table->string('reason', 255)->nullable();
            $table->morphs('document');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('created_at')->nullable();
            // (purchase_id) est déjà indexé par sa clé étrangère.
            $table->index(['shop_id', 'supplier_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_ledger_entries');
        Schema::dropIfExists('supplier_payments');
        Schema::table('devices', fn (Blueprint $table) => $table->dropConstrainedForeignId('purchase_id'));
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'supplier_id']);
            $table->dropIndex(['shop_id', 'due_on']);
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn(['due_on', 'warranty_days']);
        });
    }
};
