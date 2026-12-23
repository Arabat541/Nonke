<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Comptes existants : les gérants reçoivent le droit de gérer les crédits en difficulté. */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'credits.gerer', 'guard_name' => 'web']);

        // whereHas, et non role() : sur une base neuve, les rôles n'existent pas encore.
        User::whereHas('roles', fn ($q) => $q->where('name', 'gerant'))->get()->each->givePermissionTo('credits.gerer');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'credits.gerer')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
