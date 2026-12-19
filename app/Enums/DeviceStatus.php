<?php

namespace App\Enums;

enum DeviceStatus: string
{
    case EnStock = 'en_stock';
    case AReparer = 'a_reparer';
    case PretAVendre = 'pret_a_vendre';
    case EnTransit = 'en_transit';
    case Vendu = 'vendu';

    public function label(): string
    {
        return match ($this) {
            self::EnStock => 'En stock',
            self::AReparer => 'À réparer',
            self::PretAVendre => 'Prêt à vendre',
            self::EnTransit => 'En transit',
            self::Vendu => 'Vendu',
        };
    }

    /** @return list<self> */
    public static function sellable(): array
    {
        return [self::EnStock, self::PretAVendre];
    }
}
