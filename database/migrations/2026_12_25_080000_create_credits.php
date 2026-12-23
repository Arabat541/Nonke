<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Mentions du contrat de crédit propres à la boutique.
        Schema::table('shops', function (Blueprint $table) {
            $table->string('rccm', 60)->nullable()->after('phone_2');
            $table->string('tax_number', 60)->nullable()->after('rccm');
            $table->char('mobile_money_phone', 10)->nullable()->after('tax_number');
        });

        // Pièce d'identité d'un client commun, visible seulement dans la boutique qui l'a prise (et du patron).
        // Une correction ajoute une ligne : le contrat garde celle qui a servi.
        Schema::create('customer_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->string('type', 20);
            $table->string('number', 60);
            $table->date('issued_on');
            $table->date('expires_on');
            $table->string('photo_path', 255);
            $table->foreignId('user_id')->constrained();
            $table->timestamps();
            $table->index(['shop_id', 'customer_id']);
        });

        Schema::create('credit_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('sale_id')->unique()->constrained();
            $table->foreignId('customer_id')->constrained();
            $table->foreignId('customer_identity_id')->constrained();
            // Appareil financé ; suit un échange en SAV.
            $table->foreignId('device_id')->constrained();
            $table->string('number', 30)->nullable()->unique();
            $table->string('state', 20);
            $table->unsignedInteger('deposit');
            $table->string('rhythm', 15);
            $table->unsignedInteger('installment_amount');
            $table->string('reference_name', 120);
            $table->char('reference_phone', 10);
            $table->string('reference_link', 60);
            // Client en retard quelque part : l'accord du patron est nécessaire.
            $table->boolean('needs_patron')->default(false);
            $table->foreignId('patron_approved_by')->nullable()->constrained('users');
            $table->timestamp('patron_approved_at')->nullable();
            // Contrat : valeurs copiées à l'impression, figées à la signature.
            $table->date('issued_on')->nullable();
            $table->json('contract')->nullable();
            $table->unsignedSmallInteger('template_version')->nullable();
            $table->string('penalty_type', 15)->nullable();
            $table->unsignedInteger('penalty_value')->nullable();
            $table->string('penalty_rhythm', 10)->nullable();
            $table->unsignedSmallInteger('penalty_grace_days')->nullable();
            $table->unsignedInteger('penalty_cap')->nullable();
            $table->unsignedSmallInteger('default_days')->nullable();
            $table->unsignedSmallInteger('notice_days')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users');
            $table->date('withdrawal_ends_on')->nullable();
            $table->json('signed_photos')->nullable();
            $table->timestamp('formal_notice_at')->nullable();
            $table->foreignId('formal_notice_by')->nullable()->constrained('users');
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            // Préparé pour le futur blocage à distance (aucun code en V1).
            $table->boolean('lock_consent')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'state']);
            $table->index(['customer_id', 'state']);
            $table->index(['device_id', 'state']);
        });

        Schema::create('installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('credit_plan_id')->constrained();
            $table->unsignedSmallInteger('position');
            $table->date('due_on');
            $table->unsignedInteger('amount');
            // Sommes de credit_allocations, gardées ici pour trouver vite les retards.
            $table->unsignedInteger('paid_amount')->default(0);
            $table->unsignedInteger('penalty_paid')->default(0);
            $table->unsignedInteger('penalty_waived')->default(0);
            $table->timestamps();
            $table->unique(['credit_plan_id', 'position']);
            $table->index(['shop_id', 'due_on']);
        });

        // Paiement d'échéance (ou annulation : montants négatifs, cancels_id). Ajout seulement.
        Schema::create('credit_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('credit_plan_id')->constrained();
            $table->string('number', 30)->unique();
            $table->integer('amount');
            $table->integer('principal');
            $table->integer('penalty');
            $table->unsignedInteger('balance_after');
            $table->foreignId('cancels_id')->nullable()->unique()->constrained('credit_payments');
            $table->string('reason', 255)->nullable();
            $table->foreignId('user_id')->constrained();
            $table->string('idempotency_key', 64)->nullable()->unique();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'created_at']);
        });

        // Part d'un paiement sur une échéance. L'annulation reprend la date d'origine : à toute date, la somme est nulle.
        Schema::create('credit_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_payment_id')->constrained();
            $table->foreignId('installment_id')->constrained();
            $table->date('paid_on');
            $table->integer('principal');
            $table->integer('penalty');
            $table->index(['installment_id', 'paid_on']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('credit_payment_id')->nullable()->after('after_sale_id')->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('credit_payment_id'));
        Schema::dropIfExists('credit_allocations');
        Schema::dropIfExists('credit_payments');
        Schema::dropIfExists('installments');
        Schema::dropIfExists('credit_plans');
        Schema::dropIfExists('customer_identities');
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['rccm', 'tax_number', 'mobile_money_phone']));
    }
};
