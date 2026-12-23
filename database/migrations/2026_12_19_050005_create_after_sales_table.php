<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SAV d'un appareil vendu : ouverture, décision (réparation, échange, remboursement, refus), clôture.
        Schema::create('after_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->string('number', 30)->unique();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('sale_item_id')->constrained();
            $table->foreignId('device_id')->constrained();
            $table->foreignId('previous_after_sale_id')->nullable()->constrained('after_sales');
            $table->string('reason', 500);
            $table->string('status', 20);
            $table->string('decision', 20)->nullable();
            $table->foreignId('opened_by')->constrained('users');
            $table->timestamp('opened_at');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedInteger('repair_cost')->nullable();
            $table->foreignId('replacement_device_id')->nullable()->constrained('devices');
            $table->unsignedInteger('replacement_price')->nullable();
            $table->unsignedInteger('replacement_cost')->nullable();
            $table->unsignedInteger('complement')->nullable();
            $table->unsignedInteger('refund_amount')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();
            $table->index(['shop_id', 'status']);
            // (device_id) est déjà indexé par sa clé étrangère.
        });

        // Complément d'échange : encaissement sans vente, rattaché au SAV ; remboursement SAV : vente + SAV.
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('after_sale_id')->nullable()->after('sale_id')->constrained();
        });

        // Ligne remboursée ou échangée : l'annulation de la vente ne la remet pas en stock.
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('after_sale_id')->nullable()->constrained();
            $table->timestamp('returned_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('after_sale_id');
            $table->dropColumn('returned_at');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('after_sale_id');
        });
        Schema::dropIfExists('after_sales');
    }
};
