<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // État et facture d'achat de l'appareil, copiés à la vente : sa fiche change ensuite (retour SAV, rachat).
        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('condition', 20)->nullable()->after('unit_cost');
            $table->foreignId('purchase_id')->nullable()->after('condition')->constrained();
        });
        Schema::table('after_sales', function (Blueprint $table) {
            $table->string('replacement_condition', 20)->nullable()->after('replacement_cost');
            $table->foreignId('replacement_purchase_id')->nullable()->after('replacement_condition')->constrained('purchases');
            $table->index(['shop_id', 'closed_at']);
        });

        // Lignes d'avant cette étape : la fiche d'aujourd'hui est la seule source.
        DB::statement("UPDATE sale_items i JOIN devices d ON d.id = i.item_id SET i.`condition` = d.`condition`, i.purchase_id = d.purchase_id WHERE i.item_type = 'device'");
        DB::statement('UPDATE after_sales a JOIN devices d ON d.id = a.replacement_device_id SET a.replacement_condition = d.`condition`, a.replacement_purchase_id = d.purchase_id');

        Schema::table('sales', fn (Blueprint $table) => $table->index(['shop_id', 'cancelled_at']));
        Schema::table('credit_plans', fn (Blueprint $table) => $table->index(['shop_id', 'signed_at']));
        Schema::table('cash_movements', fn (Blueprint $table) => $table->index(['shop_id', 'type', 'created_at']));
        Schema::table('supplier_ledger_entries', fn (Blueprint $table) => $table->index(['shop_id', 'created_at']));

        // Fichiers demandés depuis les rapports. Pas de shop_id : boutiques figées dans `filters`, accès de l'auteur seul.
        Schema::create('report_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('report', 40);
            $table->string('format', 10);
            $table->json('filters');
            $table->string('status', 20);
            $table->string('path', 255)->nullable();
            $table->string('error', 255)->nullable();
            $table->boolean('with_costs')->default(false);
            $table->timestamp('expires_at')->index();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
        Schema::table('supplier_ledger_entries', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'created_at']));
        Schema::table('cash_movements', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'type', 'created_at']));
        Schema::table('credit_plans', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'signed_at']));
        Schema::table('sales', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'cancelled_at']));
        Schema::table('after_sales', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'closed_at']);
            $table->dropConstrainedForeignId('replacement_purchase_id');
            $table->dropColumn('replacement_condition');
        });
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('purchase_id');
            $table->dropColumn('condition');
        });
    }
};
