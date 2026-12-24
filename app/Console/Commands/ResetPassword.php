<?php

namespace App\Console\Commands;

use App\Actions\ChangePassword;
use App\Models\User;
use App\Rules\NotObviousPassword;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/** Secours : un patron qui a perdu son mot de passe n'a personne au-dessus de lui pour le changer. */
class ResetPassword extends Command
{
    protected $signature = 'nonke:reset-password {phone : Numéro de téléphone du compte}';

    protected $description = "Change le mot de passe d'un compte et ferme ses sessions";

    public function handle(ChangePassword $changePassword): int
    {
        $phone = Phone::normalize($this->argument('phone'));
        $user = User::where('phone', $phone)->first();
        if (! $user) {
            $this->error('Aucun compte avec ce numéro.');

            return self::FAILURE;
        }

        $password = (string) $this->secret("Nouveau mot de passe de {$user->name} (8 caractères minimum)");
        $validator = Validator::make(['password' => $password, 'password_confirmation' => (string) $this->secret('Confirmez le mot de passe')], [
            'password' => ['required', 'min:8', 'confirmed', new NotObviousPassword($phone)],
        ], [], ['password' => 'mot de passe']);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $changePassword->handle($user, $password);
        RateLimiter::clear('connexion|'.$phone);
        $this->info("Mot de passe changé pour {$user->name}.".($user->is_active ? '' : ' Attention : ce compte est désactivé.'));

        return self::SUCCESS;
    }
}
