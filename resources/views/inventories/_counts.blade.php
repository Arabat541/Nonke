{{-- Ligne d'accessoire : compté, vendu / rendu depuis le comptage (signé, vrai signe moins), attendu (en stock). --}}
Compté {{ $counted }} · Vendu / rendu depuis {{ $moved < 0 ? '−'.abs($moved) : ($moved > 0 ? '+'.$moved : '0') }} · Attendu {{ $expected }}
