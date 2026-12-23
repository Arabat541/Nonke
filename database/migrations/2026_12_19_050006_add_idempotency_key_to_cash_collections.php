<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_collections', function (Blueprint $table) {
            // Jeton de la collecte saisie à l'écran : un double envoi ne crée qu'une collecte.
            $table->string('idempotency_key', 64)->nullable()->unique()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('cash_collections', fn (Blueprint $table) => $table->dropColumn('idempotency_key'));
    }
};
