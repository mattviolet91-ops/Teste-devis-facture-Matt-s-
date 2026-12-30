<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formulaire envoyé après expiration de la session (page restée ouverte trop longtemps) :
 * sa saisie a été gardée (voir bootstrap/app.php). Au retour sur la page — directement,
 * ou après s'être reconnecté —, le formulaire est ré-affiché rempli, rien n'est perdu.
 */
class RestoreExpiredForm
{
    public const KEY = 'expired_form';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->hasSession() && ($saved = $request->session()->get(self::KEY))) {
            if (($saved['at'] ?? 0) < now()->subDay()->timestamp) {
                $request->session()->forget(self::KEY);
            } elseif ($request->user() && ($saved['url'] ?? null) === $request->fullUrl()) {
                $request->session()->forget(self::KEY);
                $request->session()->now('_old_input', $saved['input'] ?? []);
                // En orange : rien n'est encore fait, il faut toucher le bouton une seconde fois.
                $request->session()->now('warning', 'La page était restée ouverte trop longtemps. Votre saisie est gardée, mais rien n\'est encore enregistré ni envoyé. Vérifiez-la, puis touchez de nouveau le bouton.');
            } elseif (! $request->user() && $request->routeIs('login')) {
                $request->session()->now('status', 'Votre session a expiré : reconnectez-vous. Ce que vous aviez saisi est gardé et vous sera ré-affiché.');
            }
        }

        return $next($request);
    }
}
