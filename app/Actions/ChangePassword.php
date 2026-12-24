<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Change un mot de passe, ferme les sessions ouvertes avec l'ancien et l'inscrit au journal (jamais le mot de passe). */
class ChangePassword
{
    public function handle(User $user, string $password, ?string $keepSession = null): void
    {
        DB::transaction(function () use ($user, $password, $keepSession) {
            $user->forceFill(['password' => $password, 'remember_token' => null])->save();
            DB::table(config('session.table'))->where('user_id', $user->id)
                ->when($keepSession, fn ($query) => $query->where('id', '!=', $keepSession))->delete();

            activity('comptes')->performedOn($user)
                ->tap(fn ($activity) => $activity->shop_id = $user->shop_id)
                ->log('Mot de passe changé');
        });
    }
}
