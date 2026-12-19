<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Une règle de stock refuse l'opération. Porte les messages par champ, prêts pour le formulaire.
 */
class StockRuleViolation extends RuntimeException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
