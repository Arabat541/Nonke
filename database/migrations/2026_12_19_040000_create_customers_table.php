<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Clients communs à toutes les boutiques : seule la boutique d'origine est conservée.
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->index();
            $table->char('phone', 10)->unique();
            $table->string('address', 255)->nullable();
            $table->string('level', 10)->default('simple');
            $table->foreignId('origin_shop_id')->nullable()->constrained('shops')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
