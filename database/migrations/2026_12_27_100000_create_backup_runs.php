<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Un passage de la sauvegarde quotidienne par ligne ; réussi = `finished_at` rempli. */
    public function up(): void
    {
        Schema::create('backup_runs', function (Blueprint $table) {
            $table->id();
            $table->string('path', 255)->nullable();
            $table->unsignedBigInteger('database_bytes')->default(0);
            $table->unsignedInteger('files_sent')->default(0);
            $table->unsignedInteger('files_waiting')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('finished_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
    }
};
