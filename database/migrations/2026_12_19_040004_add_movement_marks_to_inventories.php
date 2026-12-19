<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Repères de mouvements : la validation corrige ce qui a bougé (ventes, abandons, annulations) depuis le comptage.
        // Nullable : un inventaire ouvert avant cette mise à jour est validé sans correction.
        Schema::table('inventories', function (Blueprint $table) {
            $table->unsignedBigInteger('opened_movement_id')->nullable()->after('opened_by');
        });

        Schema::table('inventory_counts', function (Blueprint $table) {
            $table->unsignedBigInteger('movement_mark')->nullable()->after('counted_quantity');
        });

        Schema::table('inventory_lines', function (Blueprint $table) {
            $table->integer('moved')->default(0)->after('counted');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_lines', fn (Blueprint $table) => $table->dropColumn('moved'));
        Schema::table('inventory_counts', fn (Blueprint $table) => $table->dropColumn('movement_mark'));
        Schema::table('inventories', fn (Blueprint $table) => $table->dropColumn('opened_movement_id'));
    }
};
