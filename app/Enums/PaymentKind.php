<?php

namespace App\Enums;

enum PaymentKind: string
{
    case Encaissement = 'encaissement';
    case Remboursement = 'remboursement';

    public function label(): string
    {
        return match ($this) {
            self::Encaissement => 'Encaissement',
            self::Remboursement => 'Remboursement',
        };
    }
}
