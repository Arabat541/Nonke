<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Dépenses prévues par le patron (loyer, électricité…) : « à approuver » dès que l'échéance est atteinte.
        Schema::create('recurring_expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained();
            $table->string('label', 150);
            $table->unsignedBigInteger('planned_amount');
            $table->string('rhythm', 20);
            $table->date('next_due_on');
            $table->boolean('approvable_by_manager')->default(true);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['shop_id', 'active', 'next_due_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_expenses');
    }
};
