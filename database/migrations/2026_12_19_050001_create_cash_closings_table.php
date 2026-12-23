<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Clôture du tiroir en trois temps : comptage, vérification (par un autre), clôture vers le coffre.
        Schema::create('cash_closings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->string('status', 20);
            $table->unsignedBigInteger('movement_mark')->nullable();
            $table->json('expected')->nullable();
            $table->json('counted')->nullable();
            $table->json('differences')->nullable();
            $table->string('note', 255)->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users');
            $table->timestamp('counted_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users');
            $table->timestamp('verified_at')->nullable();
            $table->string('recount_note', 255)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_closings');
    }
};
