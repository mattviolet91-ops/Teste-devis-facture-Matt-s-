<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'geolocation=(), microphone=(), payment=()',
            'Content-Security-Policy' => implode('; ', [
                "default-src 'self'",
                "script-src 'self'",
                "style-src 'self' 'unsafe-inline'",
                // Vue aérienne du métré : photos aériennes et cadastre de l'IGN (Géoplateforme de l'État).
                "img-src 'self' data: blob: https://data.geopf.fr",
                "font-src 'self'",
                // Suggestions d'adresses et recherche d'adresse de la vue aérienne : Géoplateforme de l'État.
                "connect-src 'self' https://data.geopf.fr",
                // Paiement par carte : envoi du formulaire signé vers myPOS.
                "form-action 'self' https://www.mypos.com",
                "frame-ancestors 'none'",
                "base-uri 'self'",
                "object-src 'none'",
            ]),
        ];

        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
