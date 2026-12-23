<?php

namespace App\Enums;

enum DeviceStatus: string
{
    case EnStock = 'en_stock';
    case AReparer = 'a_reparer';
    case PretAVendre = 'pret_a_vendre';
    case EnTransit = 'en_transit';
    case Vendu = 'vendu';
    case Reserve = 'reserve';
    case Perdu = 'perdu';
    case RetourFournisseur = 'retour_fournisseur';
    case Rendu = 'rendu';
    case RenduClient = 'rendu_client';

    public function label(): string
    {
        return match ($this) {
            self::EnStock => 'En stock',
            self::AReparer => 'À réparer',
            self::PretAVendre => 'Prêt à vendre',
            self::EnTransit => 'En transit',
            self::Vendu => 'Vendu',
            self::Reserve => 'Réservé',
            self::Perdu => 'Perdu',
            self::RetourFournisseur => 'Chez le fournisseur',
            self::Rendu => 'Rendu au fournisseur',
            self::RenduClient => 'Rendu au client',
        };
    }

    /** @return list<self> */
    public static function sellable(): array
    {
        return [self::EnStock, self::PretAVendre];
    }

    /**
     * Sorti pour de bon : un nouvel achat ou un troc du même IMEI rouvre la fiche.
     *
     * @return list<self>
     */
    public static function reopenable(): array
    {
        return [self::Vendu, self::Rendu, self::RenduClient];
    }
}
