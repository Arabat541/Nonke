<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Montant retiré pour chaque défaut du formulaire d'état, commun à toutes les boutiques. Une ligne absente vaut 0.
        Schema::create('deduction_rules', function (Blueprint $table) {
            $table->id();
            $table->string('point', 30);
            $table->string('answer', 10);
            $table->unsignedInteger('amount')->default(0);
            $table->timestamps();
            $table->unique(['point', 'answer']);
        });

        // Reprise d'un ancien téléphone, attachée à la vente du téléphone cédé. Validation et refus sont sur la vente.
        Schema::create('trade_ins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('sale_id')->unique()->constrained();
            // Vide jusqu'à l'encaissement : pendant l'attente, le client garde son téléphone.
            $table->foreignId('device_id')->nullable()->constrained();
            $table->foreignId('phone_model_id')->constrained();
            $table->char('imei', 15)->index();
            $table->string('storage', 30)->nullable();
            $table->string('color', 30)->nullable();
            $table->string('label', 255);
            $table->unsignedInteger('starting_value');
            $table->unsignedInteger('deductions');
            $table->unsignedInteger('suggested_price');
            $table->unsignedInteger('final_price');
            $table->timestamp('declared_at');
            $table->foreignId('declared_to')->constrained('users');
            // « vendu » si cette boutique l'avait vendu avant : il le redevient s'il est rendu au client.
            $table->string('previous_status', 20)->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'created_at']);
        });

        // Réponses du formulaire, avec la déduction appliquée ce jour-là.
        Schema::create('trade_in_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trade_in_id')->constrained();
            $table->string('point', 30);
            $table->string('answer', 10);
            $table->unsignedInteger('deduction')->default(0);
            $table->unique(['trade_in_id', 'point']);
        });

        // Fin de réparation d'un appareil « à réparer » ; un coût > 0 a sa ligne de caisse.
        Schema::create('device_repairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('device_id')->constrained();
            $table->unsignedInteger('cost');
            $table->string('place', 10)->nullable();
            $table->string('method', 20)->nullable();
            $table->string('network', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->constrained();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_repairs');
        Schema::dropIfExists('trade_in_checks');
        Schema::dropIfExists('trade_ins');
        Schema::dropIfExists('deduction_rules');
    }
};
