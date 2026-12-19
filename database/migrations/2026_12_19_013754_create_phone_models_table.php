<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Catalogue commun à toutes les boutiques : pas de shop_id.
        Schema::create('phone_models', function (Blueprint $table) {
            $table->id();
            $table->string('brand', 60);
            $table->string('name', 100);
            $table->string('category', 20)->default('telephone');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['brand', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_models');
    }
};
