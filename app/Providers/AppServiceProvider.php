<?php

namespace App\Providers;

use App\Models\User;
use App\Support\ShopContext;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Le patron a tous les droits, quelles que soient ses cases.
        Gate::before(fn (User $user) => $user->isPatron() ? true : null);
    }
}
