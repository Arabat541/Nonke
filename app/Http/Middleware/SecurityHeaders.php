<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de sécurité de toutes les pages : pas d'affichage dans un autre site, rien de chargé ni d'envoyé ailleurs.
 * Alpine évalue les expressions des vues, d'où 'unsafe-eval' ; les confirmations sont écrites dans les vues, d'où 'unsafe-inline'.
 */
class SecurityHeaders
{
    private const POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; "
        ."img-src 'self' data: blob:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->add([
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=(), payment=()',
        ]);
        // `npm run dev` sert les fichiers depuis une autre adresse.
        if (! Vite::isRunningHot()) {
            $response->headers->set('Content-Security-Policy', self::POLICY);
        }
        if (app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
