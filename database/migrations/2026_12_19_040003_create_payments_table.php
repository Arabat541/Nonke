<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ajout seulement, comme stock_movements : un remboursement est une nouvelle ligne.
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('sale_id')->nullable()->constrained();
            $table->string('kind', 20);
            $table->string('method', 20);
            $table->string('network', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->unsignedInteger('amount');
            $table->foreignId('user_id')->nullable()->constrained();
            $table->timestamp('created_at')->nullable();
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
