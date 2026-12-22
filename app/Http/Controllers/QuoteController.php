<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ProvidesEditorData;
use App\Http\Requests\QuoteRequest;
use App\Http\Requests\UrgentConfirmationRequest;
use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\TextTemplate;
use App\Services\ActivityLogger;
use App\Services\CatalogKeeper;
use App\Services\ClientLinkService;
use App\Services\ProposalService;
use App\Services\QuoteService;
use App\Services\Settings;
use App\Services\UrbanismService;
use App\Support\ListSort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

class QuoteController extends Controller
{
    use ProvidesEditorData;

    public const FILTERS = [
        'all' => 'Tous',
        'draft' => 'Brouillons',
        'sent' => 'En attente',
        'accepted' => 'Acceptés',
        'closed' => 'Refusés / expirés',
    ];

    /** Tris de la liste : libellé, sens au premier choix, ordre décrit dans chaque sens. */
    public const SORTS = [
        'recent' => ['label' => 'Récents', 'dir' => 'desc', 'desc' => 'derniers modifiés d\'abord', 'asc' => 'plus anciennes modifications d\'abord'],
        'date' => ['label' => 'Date du devis', 'dir' => 'desc', 'desc' => 'plus récents d\'abord', 'asc' => 'plus anciens d\'abord'],
        'montant' => ['label' => 'Montant', 'dir' => 'desc', 'desc' => 'du plus élevé au plus faible', 'asc' => 'du plus faible au plus élevé'],
        'client' => ['label' => 'Client A → Z', 'labels' => ['asc' => 'Client A → Z', 'desc' => 'Client Z → A'], 'dir' => 'asc', 'asc' => 'clients de A à Z', 'desc' => 'clients de Z à A'],
        'validite' => ['label' => 'Fin de validité', 'dir' => 'asc', 'asc' => 'fin de validité la plus proche d\'abord', 'desc' => 'fin de validité la plus lointaine d\'abord'],
    ];

    public function __construct(private readonly QuoteService $quotes) {}

    /** Bouton « Documents » de la barre du bas : dernière liste consultée (devis ou factures). */
    public function documents(Request $request): RedirectResponse
    {
        return redirect()->route(match ($request->session()->get('documents_tab')) {
            'invoices' => 'invoices.index',
            'requests' => 'requests.index',
            default => 'quotes.index',
        });
    }

    public function index(Request $request): View
    {
        $request->session()->put('documents_tab', 'quotes');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(self::FILTERS))],
        ]);
        $filters['status'] ??= 'all';
        $sort = ListSort::from($request, 'quotes', self::SORTS);

        $quotes = Quote::query()
            ->visibleTo($request->user())
            ->with(['client', 'creator'])
            ->when($filters['q'] ?? null, fn ($query, $q) => $query->search($q))
            ->when($filters['status'] === 'closed', fn ($query) => $query->whereIn('status', ['refused', 'expired', 'replaced', 'not_chosen']))
            ->when(! in_array($filters['status'], ['all', 'closed'], true), fn ($query) => $query->where('status', $filters['status']))
            ->tap(function (Builder $query) use ($sort) {
                // Sans date (brouillon) : la date de modification, comme dans la liste. Sans client ou sans
                // fin de validité : en dernier.
                match ($sort->key) {
                    'date' => $query->orderByRaw('COALESCE(issue_date, updated_at) '.$sort->dir),
                    'montant' => $query->orderBy('total_ttc', $sort->dir),
                    'client' => $query->orderByRaw('client_id IS NULL')->orderBy(Client::sortNameOf('quotes.client_id'), $sort->dir),
                    'validite' => $query->orderByRaw('valid_until IS NULL')->orderBy('valid_until', $sort->dir),
                    default => $query->orderBy('updated_at', $sort->dir),
                };
                $query->orderBy('id', $sort->dir);
            })
            ->paginate(25)
            ->withQueryString();

        // Propositions du même travail : lettre et nombre (« Proposition B/3 »), en une requête.
        $proposals = [];
        $groups = $quotes->getCollection()->pluck('proposal_group')->filter()->unique()->values();
        if ($groups->isNotEmpty()) {
            Quote::query()->whereIn('proposal_group', $groups)->where('status', '!=', 'replaced')->orderBy('id')->get()
                ->groupBy('proposal_group')->each(function ($members) use (&$proposals) {
                    if ($members->count() < 2) {
                        return;
                    }
                    foreach (ProposalService::letters($members) as $id => $letter) {
                        $proposals[$id] = ['letter' => $letter, 'count' => $members->count()];
                    }
                });
        }

        return view('quotes.index', compact('quotes', 'filters', 'proposals', 'sort'));
    }

    public function create(Request $request, Settings $settings): View
    {
        $client = $request->integer('client') ? Client::query()->find($request->integer('client')) : null;

        $quote = new Quote([
            'client_id' => $client?->id,
            'worksite_id' => $client?->worksites()->value('id'),
            'validity_days' => (int) $settings->get('documents.quote_validity_days', 30),
            'payment_terms' => TextTemplate::query()->ofType('payment_terms')->where('is_default', true)->value('body'),
            'notes' => TextTemplate::query()->ofType('note')->where('is_default', true)->pluck('body')->implode("\n"),
        ]);
        $quote->vat_regime = $settings->get('vat.regime');
        $quote->show_bank = (bool) $settings->get('bank.show_by_default');

        return view('quotes.edit', ['quote' => $quote] + $this->editorData($quote, $settings));
    }

    public function store(QuoteRequest $request, CatalogKeeper $keeper): RedirectResponse
    {
        $quote = $this->quotes->saveDraft(new Quote(['status' => 'draft']), $request->quoteAttributes(), $request->lines());
        ActivityLogger::log('quote.created', 'Devis créé (brouillon)', $quote);
        $kept = $request->user()?->canOpen('catalog.create') ? $keeper->keep($quote, $request->keepInCatalog()) : '';

        return redirect()->route('quotes.show', $quote)->with('status', trim('Brouillon enregistré. '.$kept));
    }

    public function show(Quote $quote): View
    {
        $quote->load(['client', 'worksite', 'lines', 'replaces', 'replacedBy', 'invoices']);

        $history = ActivityLog::query()
            ->where('subject_type', $quote->getMorphClass())
            ->where('subject_id', $quote->id)
            ->latest('id')
            ->limit(20)
            ->get();

        return view('quotes.show', [
            'quote' => $quote,
            'totals' => $this->quotes->breakdown($quote),
            'replacementProblem' => $this->quotes->replacementProblem($quote),
            'history' => $history,
            'clients' => Client::query()->alphabetical()->get(['id', 'type', 'civility', 'first_name', 'last_name', 'company_name']),
        ]);
    }

    public function edit(Quote $quote, Settings $settings): View|RedirectResponse
    {
        if (! $quote->isDraft()) {
            // Modification déjà commencée : on la reprend.
            if ($pending = Quote::query()->where('replaces_id', $quote->id)->where('status', 'draft')->first()) {
                return redirect()->route('quotes.edit', $pending);
            }

            return redirect()->route('quotes.show', $quote)
                ->with('status', 'Pour changer un devis envoyé, touchez « Modifier » : une version modifiable est préparée.');
        }

        return view('quotes.edit', ['quote' => $quote->load('lines')] + $this->editorData($quote, $settings));
    }

    public function update(QuoteRequest $request, Quote $quote, CatalogKeeper $keeper): RedirectResponse
    {
        abort_unless($quote->isDraft(), 403, 'Seul un brouillon peut être modifié.');

        $this->quotes->saveDraft($quote, $request->quoteAttributes(), $request->lines());
        ActivityLogger::log('quote.updated', 'Brouillon modifié', $quote);
        $kept = $request->user()?->canOpen('catalog.create') ? $keeper->keep($quote, $request->keepInCatalog()) : '';

        return redirect()->route('quotes.show', $quote)->with('status', trim('Brouillon enregistré. '.$kept));
    }

    /** Mise à la corbeille (tout statut), récupérable 30 jours ; impossible si le devis a été facturé. */
    public function destroy(Quote $quote): RedirectResponse
    {
        if ($quote->invoices()->whereIn('status', ['draft', ...Invoice::ISSUED])->exists()) {
            return back()->withErrors(['send' => 'Ce devis a des factures : il ne peut pas être supprimé. Annulez ou supprimez d\'abord ses factures.']);
        }

        $label = $quote->isDraft() ? 'Brouillon de devis' : "Devis {$quote->number}";
        $quote->delete();
        ActivityLogger::log('quote.deleted', "$label mis à la corbeille", $quote);

        return redirect()->route('quotes.index')->with('status', "$label placé dans la corbeille (récupérable pendant 30 jours).");
    }

    public function send(Quote $quote): RedirectResponse
    {
        abort_unless($quote->isDraft(), 403);

        if ($problems = $this->quotes->sendingProblems($quote)) {
            return back()->withErrors(['send' => $problems[0]]);
        }

        $this->quotes->send($quote);
        $sent = $quote->proposals()->filter(fn (Quote $q) => $q->sent_at && $q->sent_at->gte(now()->subMinute()));

        return redirect()->route('quotes.show', $quote)->with('status', $sent->count() > 1
            ? 'Propositions '.$sent->pluck('number')->implode(', ').' marquées comme envoyées.'
            : "Devis {$quote->number} marqué comme envoyé.");
    }

    /** Autre proposition pour le même travail (autre méthode) : copie modifiable dans le même groupe. */
    public function addProposal(Request $request, Quote $quote, ProposalService $proposals): RedirectResponse
    {
        abort_unless(ProposalService::canAdd($quote), 403, 'Ce devis ne peut plus recevoir d\'autre proposition.');
        $data = $request->validate([
            'current_label' => [$quote->proposal_label ? 'nullable' : 'required', 'string', 'max:120'],
            'new_label' => ['required', 'string', 'max:120'],
        ], [
            'current_label.required' => 'Donnez un nom à la méthode de ce devis (ex. Réfection en tuiles).',
            'new_label.required' => 'Donnez un nom à la nouvelle proposition (ex. Bac acier).',
        ]);
        // Devis déjà envoyé : son nom de méthode ne change plus (il est sur le PDF du client).
        $current = $quote->isDraft() || ! $quote->proposal_label ? trim((string) ($data['current_label'] ?? '')) : '';
        $copy = $proposals->add($quote, $current, trim($data['new_label']));

        return redirect()->route('quotes.edit', $copy)->with('status', 'Nouvelle proposition « '.$copy->proposal_label.' » : adaptez les lignes à cette méthode, puis enregistrez. Les propositions partiront ensemble.');
    }

    /** Le client préfère finalement cette proposition « Non retenu » (il en avait accepté une autre). */
    public function reopenProposal(Quote $quote, ProposalService $proposals): RedirectResponse
    {
        if ($problem = $proposals->reopenProblem($quote)) {
            return redirect()->to(route('quotes.show', $quote).'#propositions')->withErrors(['proposal' => $problem]);
        }
        $chosen = ProposalService::chosen($quote);
        $proposals->reopen($quote);

        return redirect()->route('quotes.show', $quote)->with('status', "Proposition {$quote->number} reproposée au client, valable jusqu'au {$quote->valid_until->format('d/m/Y')}. "
            .'Faites-la signer (en ligne avec son lien, ou sur place), ou touchez « Accepté » si le client vous a donné son accord. '
            ."D'ici là, la proposition {$chosen->number} reste acceptée.");
    }

    /** Le client garde la proposition qu'il avait acceptée : celle-ci redevient « Non retenu ». */
    public function keepProposal(Quote $quote, ProposalService $proposals): RedirectResponse
    {
        $chosen = ProposalService::chosen($quote);
        abort_unless($chosen && in_array($quote->status, ProposalService::OPEN, true), 403);
        $proposals->keepChosen($quote);

        return redirect()->to(route('quotes.show', $quote).'#propositions')->with('status', "Le client garde la proposition {$chosen->number} : celle-ci est de nouveau « Non retenu ».");
    }

    /** Nom de la méthode d'une proposition (brouillon seulement : ensuite il est sur le PDF du client). */
    public function renameProposal(Request $request, Quote $quote): RedirectResponse
    {
        abort_unless($quote->proposal_group && $quote->isDraft(), 403);
        $data = $request->validate(['proposal_label' => ['required', 'string', 'max:120']], ['proposal_label.required' => 'Donnez un nom à la méthode.']);
        $quote->forceFill(['proposal_label' => trim($data['proposal_label'])])->save();

        return redirect()->to(route('quotes.show', $quote).'#propositions')->with('status', 'Nom de la proposition enregistré.');
    }

    /** Écran à tendre au client pendant le rendez-vous : il signe sur le téléphone de l'artisan. */
    public function onSite(Quote $quote): View
    {
        abort_unless($quote->isDraft() || $quote->canBeSignedOnline(), 403, 'Ce devis ne peut plus être signé.');
        $quote->load(['client', 'worksite', 'lines']);

        return view('quotes.on-site', [
            'quote' => $quote,
            'totals' => $this->quotes->breakdown($quote),
        ]);
    }

    public function signOnSite(Request $request, Quote $quote, ClientLinkService $links): RedirectResponse
    {
        abort_unless($quote->isDraft() || $quote->canBeSignedOnline(), 403, 'Ce devis ne peut plus être signé.');

        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'signature' => ['required', 'string', 'max:800000'],
            'agree' => ['accepted'],
        ], [
            'name.required' => 'Indiquez le nom et prénom du client.',
            'signature.required' => 'Le client doit signer dans le cadre avec le doigt.',
            'agree.accepted' => 'Cochez la case « Bon pour accord ».',
        ]);

        $previous = $quote->isDraft() ? null : ProposalService::chosen($quote);
        if ($previous && ($problem = app(ProposalService::class)->switchProblem($previous))) {
            return back()->withErrors(['signature' => $problem]);
        }
        if ($quote->isDraft()) {
            if ($problems = $this->quotes->sendingProblems($quote)) {
                return back()->withErrors(['signature' => str_replace('d\'envoyer le devis', 'de faire signer le devis', $problems[0])]);
            }
            // Le brouillon reçoit son numéro définitif avant la signature.
            $this->quotes->send($quote);
        }

        try {
            $links->sign($quote->fresh(), trim($data['name']), $data['signature'], $request->ip(), $request->userAgent(), onSite: true);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['signature' => 'La signature n\'a pas pu être lue. Effacez et signez de nouveau.']);
        }

        return redirect()->route('quotes.show', $quote)->with('status', "Devis {$quote->fresh()->number} signé sur place. Vous pouvez l'envoyer au client par email.");
    }

    /**
     * Intervention urgente déclarée après la signature : écran tendu au client, qui
     * confirme l'avoir demandée en signant sur le téléphone de l'artisan.
     */
    public function urgent(Quote $quote): View|RedirectResponse
    {
        if (! $quote->canConfirmUrgent()) {
            return redirect()->route('quotes.show', $quote);
        }

        return view('quotes.urgent', [
            'quote' => $quote->load('client'),
            'action' => route('quotes.urgent.confirm', $quote),
            'back' => route('quotes.show', $quote),
        ]);
    }

    public function confirmUrgent(UrgentConfirmationRequest $request, Quote $quote, ClientLinkService $links): RedirectResponse
    {
        abort_unless($quote->canConfirmUrgent(), 409, 'L\'intervention urgente ne peut plus être déclarée pour ce devis.');
        $data = $request->validated();

        try {
            $links->confirmUrgent($quote, trim($data['name']), trim($data['reason']), $data['signature'], $request->ip(), onSite: true);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['signature' => 'La signature n\'a pas pu être lue. Effacez et signez de nouveau.']);
        }

        return redirect()->route('quotes.show', $quote)->with('status', 'Intervention urgente confirmée par le client : le paiement est possible tout de suite.');
    }

    /** Image de la signature de confirmation d'urgence (espace de gestion uniquement). */
    /** Secteur protégé autour du chantier (abords de monument historique, site classé, SPR) : vérifié à la demande. */
    public function urbanism(Quote $quote, UrbanismService $urbanism): RedirectResponse
    {
        $address = self::worksiteAddress($quote);
        if ($address === '') {
            return redirect()->to(route('quotes.show', $quote).'#urbanisme')->withErrors(['urbanism' => 'Indiquez d\'abord l\'adresse du chantier (ou du client).']);
        }
        $result = $urbanism->check($address);
        $back = redirect()->to(route('quotes.show', $quote).'#urbanisme');
        if (! $result['ok']) {
            return $back->with('status', 'Secteur protégé : vérification impossible.')->withErrors(['urbanism' => $result['error']]);
        }

        return $back->with('status', ($result['zones'] ?? []) ? 'Chantier en secteur protégé : voir « Urbanisme ».' : 'Aucun secteur protégé trouvé à cette adresse.');
    }

    /** Adresse du chantier du devis, sinon celle du client. */
    public static function worksiteAddress(Quote $quote): string
    {
        $worksite = trim((string) $quote->worksite?->fullAddress(), ' ,');

        return $worksite !== '' ? $worksite : trim((string) $quote->client?->fullAddress(), ' ,');
    }

    public function urgentSignature(Quote $quote): Response
    {
        abort_unless($quote->urgent_signature_path && Storage::disk('local')->exists($quote->urgent_signature_path), 404);

        return Storage::disk('local')->response($quote->urgent_signature_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    /** Image de la signature du client (espace de gestion uniquement). */
    public function signature(Quote $quote): Response
    {
        abort_unless($quote->signature_path && Storage::disk('local')->exists($quote->signature_path), 404);

        return Storage::disk('local')->response($quote->signature_path, null, ['Cache-Control' => 'private, max-age=86400']);
    }

    public function accept(Quote $quote): RedirectResponse
    {
        abort_unless($quote->awaitsAnswer(), 403);
        // Le client change de proposition : l'ancienne doit pouvoir être annulée (ni facturée, ni payée).
        $previous = ProposalService::chosen($quote);
        if ($previous && ($problem = app(ProposalService::class)->switchProblem($previous))) {
            return redirect()->route('quotes.show', $quote)->withErrors(['quote' => $problem]);
        }
        $this->quotes->accept($quote);
        $closed = $quote->proposals()->where('status', 'not_chosen')->count();
        $message = match (true) {
            $previous !== null => " Il remplace la proposition {$previous->number}, marquée « Non retenu » : son chantier et ses interventions passent sur celui-ci.",
            $closed > 0 => " Les autres propositions ($closed) sont marquées « Non retenu ».",
            default => '',
        };

        return redirect()->route('quotes.show', $quote)->with('status', 'Devis accepté.'.$message);
    }

    public function refuse(Request $request, Quote $quote): RedirectResponse
    {
        abort_unless($quote->awaitsAnswer(), 403);
        $data = $request->validate(['refusal_reason' => ['nullable', 'string', 'max:500']]);
        $all = $request->boolean('all_proposals');
        $this->quotes->refuse($quote, $data['refusal_reason'] ?? null, $all);

        return redirect()->route('quotes.show', $quote)->with('status', $all && $quote->proposal_group ? 'Propositions marquées comme refusées.' : 'Devis marqué comme refusé.');
    }

    public function revise(Quote $quote): RedirectResponse
    {
        abort_if($quote->isDraft() || $quote->status === 'replaced', 403);
        if ($quote->invoices()->exists()) {
            return redirect()->route('quotes.show', $quote)
                ->withErrors(['quote' => 'Ce devis est déjà facturé : il ne peut plus être modifié. Faites un nouveau devis pour les travaux en plus.']);
        }

        $pending = Quote::query()->where('replaces_id', $quote->id)->where('status', 'draft')->first();
        $draft = $pending ?? $this->quotes->revise($quote);

        return redirect()->route('quotes.edit', $draft)
            ->with('status', "Modification du devis {$quote->number} : changez ce qu'il faut puis envoyez-le. Il deviendra {$this->quotes->versionNumber($quote->number)} et remplacera l'ancien."
                .($quote->status === 'accepted' ? ' Le client devra accepter cette nouvelle version.' : ''));
    }

    public function duplicate(Request $request, Quote $quote): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
        ]);

        $copy = $this->quotes->duplicate($quote, Client::query()->findOrFail($data['client_id']));

        return redirect()->route('quotes.edit', $copy)->with('status', 'Copie créée en brouillon.');
    }
}
