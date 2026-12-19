<?php

namespace App\Listeners;

use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;

class LogAuthEvents
{
    public function onLogin(Login $event): void
    {
        if (! $event->user instanceof User) {
            return;
        }

        $event->user->forceFill(['last_login_at' => now()])->saveQuietly();

        activity('connexion')->causedBy($event->user)->log('Connexion réussie');
    }

    public function onFailed(Failed $event): void
    {
        activity('connexion')
            ->causedBy($event->user)
            ->withProperties(['identifiant' => $event->credentials['phone'] ?? null])
            ->log('Connexion refusée');
    }

    public function subscribe(): array
    {
        return [
            Login::class => 'onLogin',
            Failed::class => 'onFailed',
        ];
    }
}
