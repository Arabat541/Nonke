<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ShopController;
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

    // Écrans réservés au patron.
    Route::middleware('role:patron')->group(function () {
        Route::resource('boutiques', ShopController::class)
            ->parameters(['boutiques' => 'shop'])
            ->except(['show', 'destroy']);
        Route::patch('/boutiques/{shop}/archiver', [ShopController::class, 'archive'])->name('boutiques.archive');
        Route::patch('/boutiques/{shop}/reactiver', [ShopController::class, 'restore'])->name('boutiques.restore');
    });
});
