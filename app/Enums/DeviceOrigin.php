<?php

namespace App\Enums;

enum DeviceOrigin: string
{
    case Achat = 'achat';
    case Troc = 'troc';

    public function label(): string
    {
        return match ($this) {
            self::Achat => 'Achat',
            self::Troc => 'Troc',
        };
    }
}
