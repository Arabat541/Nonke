<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Données nécessaires en production. Aucun compte n'est créé ici :
     * le premier patron se crée avec `php artisan nonke:create-patron`.
     */
    public function run(): void
    {
        $this->call([RolesAndPermissionsSeeder::class, SettingsSeeder::class]);
    }
}
