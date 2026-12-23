<?php

namespace App\Enums;

enum IdentityType: string
{
    case Cni = 'cni';
    case Passeport = 'passeport';
    case Permis = 'permis';
    case CarteResident = 'carte_resident';
    case CarteConsulaire = 'carte_consulaire';

    public function label(): string
    {
        return match ($this) {
            self::Cni => "Carte nationale d'identité",
            self::Passeport => 'Passeport',
            self::Permis => 'Permis de conduire',
            self::CarteResident => 'Carte de résident',
            self::CarteConsulaire => 'Carte consulaire',
        };
    }
}
