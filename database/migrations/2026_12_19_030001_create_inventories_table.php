<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Inventaire d'une boutique : comptage, puis validation par le gérant qui règle les écarts.
        Schema::create('inventories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->string('status', 20);
            $table->foreignId('opened_by')->constrained('users');
            $table->foreignId('validated_by')->nullable()->constrained('users');
            $table->timestamp('validated_at')->nullable();
            $table->string('note', 500)->nullable();
            $table->json('below_threshold')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'status']);
        });

        Schema::create('inventory_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained();
            $table->string('imei', 15);
            $table->foreignId('device_id')->nullable()->constrained();
            $table->timestamps();
            $table->unique(['inventory_id', 'imei']);
        });

        Schema::create('inventory_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained();
            $table->foreignId('accessory_id')->constrained();
            $table->unsignedInteger('counted_quantity');
            $table->string('reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['inventory_id', 'accessory_id']);
        });

        // Résultat figé à la validation.
        Schema::create('inventory_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('inventory_id')->constrained();
            $table->nullableMorphs('item');
            $table->string('label', 160);
            $table->string('imei', 15)->nullable();
            $table->integer('expected');
            $table->integer('counted');
            $table->integer('difference');
            $table->string('outcome', 20);
            $table->string('reason', 255)->nullable();
            $table->unsignedInteger('unit_cost')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_lines');
        Schema::dropIfExists('inventory_counts');
        Schema::dropIfExists('inventory_scans');
        Schema::dropIfExists('inventories');
    }
};
