<?php

namespace App\Console\Commands;

use App\Actions\CreateUser;
use App\Rules\NotObviousPassword;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

class CreatePatron extends Command
{
    protected $signature = 'nonke:create-patron {--name=} {--phone=} {--password=}';

    protected $description = 'Crée un compte patron (accès à toutes les boutiques)';

    public function handle(CreateUser $createUser): int
    {
        $data = [
            'name' => $this->option('name') ?? $this->ask('Nom complet'),
            'phone' => Phone::normalize((string) ($this->option('phone') ?? $this->ask('Numéro de téléphone'))),
            'password' => $this->option('password') ?? $this->secret('Mot de passe (8 caractères minimum)'),
        ];

        if (! $this->option('password')) {
            if ($this->secret('Confirmez le mot de passe') !== $data['password']) {
                $this->error('Les deux mots de passe ne correspondent pas.');

                return self::FAILURE;
            }
        }

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'digits:10', 'unique:users,phone'],
            'password' => ['required', 'string', 'min:8', new NotObviousPassword($data['phone'])],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $patron = $createUser->handle([...$data, 'role' => 'patron']);

        $this->info("Patron créé : {$patron->name} ({$patron->phone}).");

        return self::SUCCESS;
    }
}
