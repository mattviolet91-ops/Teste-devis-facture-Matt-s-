<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Bouton « Retour » en haut des pages : l'application installée sur le téléphone
 * n'a pas de flèche retour. Les pages principales (listes, accueil, réglages)
 * n'en ont pas ; les autres renvoient vers leur page parente. Le script revient
 * plutôt à la page précédente quand c'est une page de l'application (et pas un formulaire).
 */
final class BackLink
{
    /** Pages principales : pas de bouton retour. */
    private const TOP = [
        'dashboard', 'clients.index', 'quotes.index', 'invoices.index', 'requests.index', 'planning.index', 'payments.index', 'expenses.index',
        'reminders.index', 'photos.index', 'maintenance.index', 'statistics', 'catalog.index', 'emails.index', 'reviews.index',
        'search', 'trash.index', 'archives.index', 'documents',
        // Signature sur place : écran tendu au client, avec son propre lien de retour.
        'quotes.on-site',
    ];

    public static function for(Request $request): ?string
    {
        $route = $request->route();
        $name = $route instanceof Route ? (string) $route->getName() : '';
        if ($name === '' || in_array($name, self::TOP, true) || str_starts_with($name, 'settings.')) {
            return null;
        }

        $param = fn (string $key) => $route->parameter($key);
        $id = fn ($model) => is_object($model) ? $model->getKey() : $model;

        return match (true) {
            in_array($name, ['clients.show', 'clients.create', 'clients.import', 'clients.import.preview'], true) => route('clients.index'),
            $name === 'clients.edit' => route('clients.show', $id($param('client'))),
            $name === 'worksites.create' => route('clients.show', $id($param('client'))),
            $name === 'worksites.edit', $name === 'photos.worksite' => self::worksiteClient($param('worksite')),
            $name === 'photos.simulate' => $request->query('devis') ? route('quotes.show', (int) $request->query('devis')) : self::photoPage($param('photo')),
            $name === 'photos.simulator' => match (true) {
                (bool) $request->query('devis') => route('quotes.show', (int) $request->query('devis')),
                (bool) $request->query('client') => route('clients.show', (int) $request->query('client')),
                default => route('photos.index'),
            },
            in_array($name, ['quotes.show', 'quotes.create', 'quotes.express', 'quotes.express.preview', 'quotes.express.store'], true) => route('quotes.index'),
            in_array($name, ['quotes.edit', 'quotes.signature'], true) => route('quotes.show', $id($param('quote'))),
            in_array($name, ['invoices.show', 'invoices.create'], true) => route('invoices.index'),
            in_array($name, ['expenses.project', 'expenses.create', 'expenses.general'], true) => route('expenses.index'),
            in_array($name, ['invoices.edit', 'reminders.show'], true) => route('invoices.show', $id($param('invoice'))),
            in_array($name, ['planning.show', 'planning.create'], true) => route('planning.index'),
            $name === 'planning.edit' => route('planning.show', $id($param('intervention'))),
            $name === 'reports.show' => self::reportClient($param('report')),
            $name === 'reports.edit' => route('reports.show', $id($param('report'))),
            $name === 'requests.show' => route('requests.index'),
            $name === 'maintenance.show' => route('maintenance.index'),
            $name === 'reviews.show' => route('reviews.index'),
            $name === 'emails.show' => route('emails.index'),
            $name === 'archives.show' => route('archives.index'),
            in_array($name, ['catalog.create', 'catalog.edit'], true) => route('catalog.index'),
            default => route('dashboard'),
        };
    }

    private static function worksiteClient(mixed $worksite): string
    {
        return is_object($worksite) && $worksite->client_id ? route('clients.show', $worksite->client_id) : route('clients.index');
    }

    /** Simulation de couleur : retour aux photos du chantier, sinon à la fiche client. */
    private static function photoPage(mixed $photo): string
    {
        if (! is_object($photo)) {
            return route('photos.index');
        }

        return $photo->worksite_id ? route('photos.worksite', $photo->worksite_id) : ($photo->client_id ? route('clients.show', $photo->client_id) : route('photos.index'));
    }

    private static function reportClient(mixed $report): string
    {
        return is_object($report) && $report->client_id ? route('clients.show', $report->client_id) : route('clients.index');
    }
}
