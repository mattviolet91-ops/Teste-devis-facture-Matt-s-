<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Formulaire avec un fichier, préparé et envoyé par public/js/app.js (en-tête X-File-Form),
 * car Safari sur iPhone l'enverrait vide. Au lieu d'être redirigé, le téléphone reçoit
 * l'adresse de la page à ouvrir : les messages (« Enregistré », erreurs de saisie…) restent
 * pour cette page, et le repère dans la page (« #documents ») n'est pas perdu.
 */
class AnswerFileForm
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->headers->has('X-File-Form') || ! $response->isRedirection() || ! $response->headers->has('Location')) {
            return $response;
        }

        $answer = new JsonResponse(['url' => $response->headers->get('Location')]);
        foreach ($response->headers->getCookies() as $cookie) {
            $answer->headers->setCookie($cookie);
        }

        return $answer;
    }
}
