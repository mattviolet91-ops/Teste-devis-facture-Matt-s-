<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Measurement;
use App\Models\Quote;
use App\Support\Guide;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Mode hors connexion : page de secours, jeton pour les envois différés, pages à garder sur le téléphone. */
class OfflineController extends Controller
{
    public function page(): View
    {
        return view('offline');
    }

    /** Jeton de sécurité à jour, pour envoyer les formulaires remplis sans réseau. */
    public function token(): JsonResponse
    {
        return response()->json(['token' => csrf_token()])->header('Cache-Control', 'no-store');
    }

    /** Pages à télécharger pour les consulter sans réseau (sur un toit, en cave…). */
    public function pages(): JsonResponse
    {
        $urls = [
            route('dashboard'), route('clients.index'), route('quotes.index'), route('invoices.index'),
            route('planning.index'), route('planning.index', ['date' => today()->addWeek()->toDateString()]),
            route('quotes.create'), route('invoices.create'), route('clients.create'), route('planning.create'),
            route('catalog.index'), route('maintenance.index'), route('reminders.index'), route('payments.index'),
            route('measurements.index'), route('measurements.create'),
            route('guide'), ...Guide::images(auth()->user()),
        ];

        $clients = Client::query()->latest('updated_at')->pluck('id');
        foreach ($clients as $id) {
            $urls[] = route('clients.show', $id);
        }
        // Devis et factures : ceux que ce compte peut voir (un commercial : les siens).
        foreach (Quote::query()->visibleTo(auth()->user())->latest('updated_at')->limit(60)->pluck('id') as $id) {
            $urls[] = route('quotes.show', $id);
        }
        foreach (Invoice::query()->visibleTo(auth()->user())->latest('updated_at')->limit(60)->pluck('id') as $id) {
            $urls[] = route('invoices.show', $id);
        }
        // Métrés : la page et le formulaire, pour les compléter sur le toit sans réseau.
        foreach (Measurement::query()->visibleTo(auth()->user())->latest('updated_at')->limit(30)->pluck('id') as $id) {
            $urls[] = route('measurements.show', $id);
            $urls[] = route('measurements.edit', $id);
        }
        for ($page = 2; $page <= (int) ceil($clients->count() / 25); $page++) {
            $urls[] = route('clients.index', ['page' => $page]);
        }

        // Compte commercial : on ne propose pas les pages qu'il ne peut pas ouvrir.
        $user = auth()->user();
        $urls = array_filter($urls, function (string $url) use ($user) {
            if (str_contains($url, '/images/guide/')) {
                return true;
            }
            try {
                return $user->canOpen((string) app('router')->getRoutes()->match(Request::create($url))->getName());
            } catch (\Throwable) {
                return false;
            }
        });

        return response()->json(['urls' => array_values(array_unique($urls))])->header('Cache-Control', 'no-store');
    }
}
