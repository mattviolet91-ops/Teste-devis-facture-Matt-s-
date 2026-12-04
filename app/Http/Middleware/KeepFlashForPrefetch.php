<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pages téléchargées en arrière-plan pour le mode hors réseau (en-tête X-Prefetch) :
 * elles ne « consomment » pas le message affiché après un enregistrement (« Métré
 * enregistré », erreurs…), qui reste pour la page que la personne va voir, et elles
 * sont gardées sans ce message.
 */
class KeepFlashForPrefetch
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has('X-Prefetch') || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $values = [];
        foreach ((array) $session->get('_flash.old', []) as $key) {
            if ($session->has($key)) {
                $values[$key] = $session->get($key);
            }
        }
        // Page gardée sans les messages du moment…
        $session->forget(array_keys($values));
        view()->share('errors', new ViewErrorBag);

        $response = $next($request);

        // …qui restent pour la prochaine page affichée.
        foreach ($values as $key => $value) {
            $session->put($key, $value);
        }
        $session->put('_flash.old', []);
        $session->put('_flash.new', array_values(array_unique(array_merge((array) $session->get('_flash.new', []), array_keys($values)))));

        return $response;
    }
}
