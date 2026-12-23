<?php

namespace App\Support;

use App\Models\User;

/** Qui voit les fournisseurs, et qui voit les montants qui les concernent. */
class SupplierAccess
{
    public static function seesSuppliers(User $user): bool
    {
        return $user->canAny(['stock.acheter', 'fournisseurs.gerer', 'fournisseurs.payer', 'fournisseurs.retourner', 'marges.voir']);
    }

    public static function seesAmounts(User $user): bool
    {
        return $user->canAny(['marges.voir', 'fournisseurs.payer']);
    }
}
