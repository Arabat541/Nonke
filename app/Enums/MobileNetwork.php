<?php

namespace App\Enums;

enum MobileNetwork: string
{
    case Orange = 'orange';
    case Mtn = 'mtn';
    case Moov = 'moov';
    case Wave = 'wave';

    public function label(): string
    {
        return match ($this) {
            self::Orange => 'Orange Money',
            self::Mtn => 'MTN MoMo',
            self::Moov => 'Moov Money',
            self::Wave => 'Wave',
        };
    }
}
