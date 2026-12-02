<?php

namespace App\Http\Controllers;

use App\Http\Requests\ClientRequest;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Worksite;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ClientController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(Client::TYPES))],
            'status' => ['nullable', Rule::in(array_keys(Client::STATUSES))],
            'source' => ['nullable', Rule::in(array_keys(Client::SOURCES))],
            'sort' => ['nullable', Rule::in(['recent', 'az'])],
        ]);
        $filters['sort'] ??= 'recent';

        $clients = Client::query()
            ->withCount('worksites')
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->searchWithWorksites($q))
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['source'] ?? null, fn ($query, $source) => $query->where('source', $source))
            ->when($filters['sort'] === 'az', fn ($query) => $query->alphabetical(), fn ($query) => $query->latest('updated_at'))
            ->paginate(25)
            ->withQueryString();

        return view('clients.index', compact('clients', 'filters'));
    }

    public function create(): View
    {
        return view('clients.create', ['client' => new Client(['type' => 'particulier', 'status' => 'prospect'])]);
    }

    public function store(ClientRequest $request): RedirectResponse
    {
        // Avertit si une fiche existe déjà avec ce téléphone ou cet email.
        if (! $request->boolean('confirm_duplicate')) {
            $duplicates = Client::findDuplicates($request->input('phone'), $request->input('email'));
            if ($duplicates->isNotEmpty()) {
                return back()->withInput()->with('duplicates', $duplicates->map(fn (Client $c) => [
                    'name' => $c->displayName(),
                    'detail' => collect([$c->phone, $c->email, $c->city])->filter()->implode(' · '),
                    'url' => route('clients.show', $c),
                ])->all());
            }
        }

        $client = DB::transaction(function () use ($request) {
            $client = Client::query()->create($request->safe()->except('create_worksite', 'confirm_duplicate'));
            ActivityLogger::log('client.created', "Client créé : {$client->displayName()}", $client);

            // Chantier à l'adresse du client (cas le plus fréquent chez un particulier).
            if ($request->boolean('create_worksite') && $client->address && $client->postal_code && $client->city) {
                $worksite = $client->worksites()->create($client->only('address', 'postal_code', 'city'));
                ActivityLogger::log('worksite.created', "Chantier créé : {$worksite->fullAddress()}", $worksite);
            }

            return $client;
        });

        return redirect()->route('clients.show', $client)->with('status', 'Client enregistré.');
    }

    public function show(Client $client): View
    {
        $user = auth()->user();
        $client->load([
            'worksites.photos',
            'quotes' => fn ($q) => $q->visibleTo($user),
            'invoices' => fn ($q) => $q->visibleTo($user),
            'attachments.quote', 'attachments.invoice', 'wixArchives', 'maintenanceReminders', 'reports']);

        $history = ActivityLog::query()
            ->with('user')
            ->where(function ($query) use ($client) {
                $query->where(fn ($q) => $q->where('subject_type', $client->getMorphClass())->where('subject_id', $client->id))
                    ->orWhere(fn ($q) => $q->where('subject_type', (new Worksite)->getMorphClass())
                        ->whereIn('subject_id', Worksite::withTrashed()->where('client_id', $client->id)->select('id')));
            })
            ->latest('id')
            ->limit(30)
            ->get();

        $measurements = Measurement::query()->where('client_id', $client->id)->visibleTo($user)->latest('id')->get();

        return view('clients.show', compact('client', 'history', 'measurements'));
    }

    public function edit(Client $client): View
    {
        return view('clients.edit', compact('client'));
    }

    public function update(ClientRequest $request, Client $client): RedirectResponse
    {
        $client->fill($request->safe()->except('create_worksite', 'confirm_duplicate'));
        $changes = $client->describeChanges();
        $client->save();

        if ($changes) {
            ActivityLogger::log('client.updated', 'Fiche client modifiée', $client, ['modifications' => $changes]);
        }

        return redirect()->route('clients.show', $client)->with('status', 'Client enregistré.');
    }

    public function destroy(Client $client): RedirectResponse
    {
        // Les factures et les devis doivent rester rattachés à leur client.
        if ($client->invoices()->withTrashed()->exists()) {
            return back()->withErrors(['client' => 'Ce client a des factures : il ne peut pas être mis à la corbeille (conservation obligatoire des factures pendant 10 ans).']);
        }
        if ($client->quotes()->exists()) {
            return back()->withErrors(['client' => 'Ce client a des devis : il ne peut pas être mis à la corbeille. Supprimez d\'abord ses brouillons ; un devis envoyé est conservé.']);
        }

        if (Payment::query()->where('client_id', $client->id)->exists()) {
            return back()->withErrors(['client' => 'Ce client a des encaissements enregistrés : il ne peut pas être mis à la corbeille.']);
        }
        if (PaymentRequest::query()->where('client_id', $client->id)->where('status', 'pending')->exists()) {
            return back()->withErrors(['client' => 'Ce client a un lien de paiement en attente : annulez-le d\'abord (Paiements → Liens de paiement en attente).']);
        }

        $client->delete();
        ActivityLogger::log('client.deleted', "Client mis à la corbeille : {$client->displayName()}", $client);

        return redirect()->route('clients.index')->with('status', 'Client placé dans la corbeille (récupérable pendant 30 jours).');
    }
}
