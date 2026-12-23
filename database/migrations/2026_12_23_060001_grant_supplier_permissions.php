<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Comptes existants : qui achète du stock peut payer le fournisseur, les gérants peuvent lui renvoyer un article.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['fournisseurs.gerer', 'fournisseurs.payer', 'fournisseurs.retourner'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        // whereHas, et non role()/permission() : sur une base neuve, rôles et droits n'existent pas encore.
        User::whereHas('permissions', fn ($q) => $q->where('name', 'stock.acheter'))
            ->get()->each->givePermissionTo('fournisseurs.payer');
        User::whereHas('roles', fn ($q) => $q->where('name', 'gerant'))
            ->get()->each->givePermissionTo('fournisseurs.retourner');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('name', 'like', 'fournisseurs.%')->get()->each->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
