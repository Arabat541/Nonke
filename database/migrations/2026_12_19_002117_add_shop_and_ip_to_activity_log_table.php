<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('activitylog.table_name'), function (Blueprint $table) {
            $table->foreignId('shop_id')->nullable()->after('log_name')->constrained('shops');
            $table->string('ip_address', 45)->nullable()->after('properties');
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table(config('activitylog.table_name'), function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'created_at']);
            $table->dropConstrainedForeignId('shop_id');
            $table->dropColumn('ip_address');
        });
    }
};
