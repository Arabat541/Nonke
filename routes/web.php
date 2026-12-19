<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserPermissionController;
use App\Http\Controllers\ShopContextController;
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

    // Écrans réservés au patron.
    Route::middleware('role:patron')->group(function () {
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
