<?php

namespace App\Enums;

enum DeviceCondition: string
{
    case Neuf = 'neuf';
    case Occasion = 'occasion';

    public function label(): string
    {
        return match ($this) {
            self::Neuf => 'Neuf',
            self::Occasion => 'Occasion',
        };
    }
}
