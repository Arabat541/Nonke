<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Levée quand on crée une donnée propre à une boutique sans savoir laquelle
 * (patron en vue « toutes les boutiques », tâche de fond sans contexte).
 */
class MissingShopContext extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Choisissez une boutique avant d\'enregistrer cette opération.');
    }
}
