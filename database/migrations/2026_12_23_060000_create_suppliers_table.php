<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fournisseurs communs à toutes les boutiques (les comptes, eux, sont par boutique).
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('contact_name', 120)->nullable();
            $table->char('phone', 10)->nullable()->index();
            $table->char('phone2', 10)->nullable();
            $table->string('city', 80)->nullable();
            $table->string('address', 255)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->unsignedSmallInteger('warranty_days')->default(0);
            $table->text('note')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
