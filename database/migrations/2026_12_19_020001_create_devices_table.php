<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Un téléphone ou une tablette par ligne, suivi par son IMEI (unique dans tout le réseau).
        Schema::create('devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('phone_model_id')->constrained();
            $table->char('imei', 15)->unique();
            $table->string('condition', 10);
            $table->string('status', 20);
            $table->string('origin', 10);
            $table->unsignedInteger('acquisition_cost');
            $table->unsignedInteger('repair_cost')->default(0);
            $table->unsignedInteger('sale_price')->nullable();
            $table->string('storage', 30)->nullable();
            $table->string('color', 30)->nullable();
            // Préparé pour le futur blocage à distance (aucun code en V1), quelle que soit la marque.
            $table->string('lock_status', 20)->default('aucun');
            $table->timestamps();
            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'phone_model_id', 'condition']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('devices');
    }
};
