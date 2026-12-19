<?php

namespace App\Http\Middleware;

use App\Models\Shop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Déconnecte un compte désactivé, ou rattaché à une boutique archivée, dès sa requête suivante.
 */
class EnsureAccountIsUsable
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $shopArchived = $user?->shop_id
            && Shop::whereKey($user->shop_id)->where('is_active', false)->exists();

        if ($user && (! $user->is_active || $shopArchived)) {
            $message = $user->is_active
                ? 'Votre boutique est archivée. Adressez-vous au patron.'
                : 'Ce compte est désactivé. Adressez-vous au patron.';

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['phone' => $message]);
        }

        return $next($request);
    }
}
