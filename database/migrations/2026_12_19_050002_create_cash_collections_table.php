<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Collecte du coffre par le patron : attendu et collecté par poche (clés CashBucket). Ajout seul.
        Schema::create('cash_collections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->json('expected');
            $table->json('collected');
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->constrained();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_collections');
    }
};
