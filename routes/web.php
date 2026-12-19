<?php

use App\Http\Controllers\AccessoryController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PhoneModelController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\ShopContextController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserPermissionController;
use App\Http\Middleware\EnsureAccountIsUsable;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/connexion', [LoginController::class, 'create'])->name('login');
    Route::post('/connexion', [LoginController::class, 'store'])->name('login.store');
});

Route::middleware(['auth', EnsureAccountIsUsable::class])->group(function () {
    Route::post('/deconnexion', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('/boutique-consultee', [ShopContextController::class, 'update'])->name('shop-context.update');

    Route::middleware('can:parametres.gerer')->group(function () {
        Route::get('/reglages', [SettingController::class, 'edit'])->name('reglages.edit');
        Route::put('/reglages', [SettingController::class, 'update'])->name('reglages.update');
    });

    // Création d'un modèle ou d'un accessoire : le patron, ou depuis un arrivage (droit d'achat).
    Route::post('/catalogue/modeles', [PhoneModelController::class, 'store'])->name('modeles.store');
    Route::post('/catalogue/accessoires', [AccessoryController::class, 'store'])->name('accessoires.store');

    // Écrans réservés au patron.
    Route::middleware('role:patron')->group(function () {
        Route::get('/catalogue', [CatalogController::class, 'index'])->name('catalogue.index');
        Route::resource('catalogue/modeles', PhoneModelController::class)
            ->names('modeles')->parameters(['modeles' => 'phoneModel'])->only(['create', 'edit', 'update']);
        Route::patch('/catalogue/modeles/{phoneModel}/archiver', [PhoneModelController::class, 'archive'])->name('modeles.archive');
        Route::patch('/catalogue/modeles/{phoneModel}/reactiver', [PhoneModelController::class, 'restore'])->name('modeles.restore');
        Route::resource('catalogue/accessoires', AccessoryController::class)
            ->names('accessoires')->parameters(['accessoires' => 'accessory'])->only(['create', 'edit', 'update']);
        Route::patch('/catalogue/accessoires/{accessory}/archiver', [AccessoryController::class, 'archive'])->name('accessoires.archive');
        Route::patch('/catalogue/accessoires/{accessory}/reactiver', [AccessoryController::class, 'restore'])->name('accessoires.restore');

        Route::resource('boutiques', ShopController::class)
            ->parameters(['boutiques' => 'shop'])
            ->except(['show', 'destroy']);
        Route::patch('/boutiques/{shop}/archiver', [ShopController::class, 'archive'])->name('boutiques.archive');
        Route::patch('/boutiques/{shop}/reactiver', [ShopController::class, 'restore'])->name('boutiques.restore');

        Route::resource('utilisateurs', UserController::class)
            ->parameters(['utilisateurs' => 'user'])
            ->except(['show', 'destroy']);
        Route::patch('/utilisateurs/{user}/activation', [UserController::class, 'toggle'])->name('utilisateurs.toggle');
        Route::get('/utilisateurs/{user}/droits', [UserPermissionController::class, 'edit'])->name('utilisateurs.droits.edit');
        Route::put('/utilisateurs/{user}/droits', [UserPermissionController::class, 'update'])->name('utilisateurs.droits.update');

        Route::get('/journal', [ActivityLogController::class, 'index'])->name('journal.index');
    });
});
