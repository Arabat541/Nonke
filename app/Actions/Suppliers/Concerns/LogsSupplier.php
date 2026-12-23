<?php

namespace App\Actions\Suppliers\Concerns;

use App\Models\Purchase;
use App\Models\SupplierPayment;
use App\Models\SupplierReturn;
use App\Models\User;

trait LogsSupplier
{
    /** Journal `fournisseur`, dans la boutique du compte, ou celle qui renvoie pour un retour. */
    protected function logSupplier(User $actor, SupplierPayment|Purchase|SupplierReturn $subject, string $description, array $properties): void
    {
        activity('fournisseur')->performedOn($subject)->causedBy($actor)->withProperties($properties)
            ->tap(fn ($activity) => $activity->shop_id = $subject->shop_id)
            ->log($description);
    }
}
