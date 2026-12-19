<?php

namespace App\Enums;

/** « Poche » d'un lieu de caisse : les espèces, ou un réseau de mobile money. */
enum CashBucket: string
{
    case Especes = 'especes';
    case Orange = 'orange';
    case Mtn = 'mtn';
    case Moov = 'moov';
    case Wave = 'wave';

    public function label(): string
    {
        return $this->network()?->label() ?? 'Espèces';
    }

    public function method(): PaymentMethod
    {
        return $this === self::Especes ? PaymentMethod::Especes : PaymentMethod::MobileMoney;
    }

    public function network(): ?MobileNetwork
    {
        return $this === self::Especes ? null : MobileNetwork::from($this->value);
    }

    public static function of(PaymentMethod $method, ?MobileNetwork $network): self
    {
        return $method === PaymentMethod::Especes ? self::Especes : self::from($network->value);
    }
}
