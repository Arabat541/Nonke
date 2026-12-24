<?php

namespace App\Rules;

use App\Support\Phone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Refuse les mots de passe essayés en premier : le numéro du compte, une suite, un caractère répété, le nom de l'enseigne. */
class NotObviousPassword implements ValidationRule
{
    private const COMMON = ['password', 'motdepasse', 'azertyuiop', 'qwertyuiop', 'abidjan', 'abengourou', 'nonke', 'nonké', 'boutique', 'telephone', 'téléphone'];

    public function __construct(private readonly ?string $phone) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $password = mb_strtolower((string) $value);
        $digits = preg_replace('/\D/', '', $password);
        // « nonke2026 » ou « password123 » ne valent pas mieux que le mot seul.
        $word = rtrim($password, '0123456789!.@#*-_ ');

        $obvious = in_array($word, self::COMMON, true)
            || count(array_unique(mb_str_split($password))) <= 2
            || (ctype_digit($password) && (str_contains('01234567890123456789', $password) || str_contains('98765432109876543210', $password)))
            || ($this->phone && strlen($digits) >= 8 && $digits === $password && str_contains(Phone::normalize($this->phone), $digits));

        if ($obvious) {
            $fail('Ce mot de passe est trop facile à deviner. Choisissez-en un autre.');
        }
    }
}
