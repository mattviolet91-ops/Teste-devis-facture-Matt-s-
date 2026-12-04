@extends('layouts.app', ['title' => 'Devis '.$quote->displayNumber()])

@php
    use App\Services\ProposalService;
    use App\Support\Money;

    // Plusieurs propositions pour le même travail (calculées une fois pour la page).
    $proposals = $quote->proposals();
    $proposalLetters = ProposalService::letters($proposals);

    $meta = $quote->issue_date
        ? ['Émis le '.$quote->issue_date->format('d/m/Y'), 'Valable jusqu\'au '.$quote->valid_until->format('d/m/Y')]
        : ['Valable '.$quote->validity_days.' jours à compter de l\'envoi'];
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Devis {{ $quote->displayNumber() }}</h1>
            @if ($proposals->count() > 1)
                <p class="proposal-head"><span class="proposal-letter" aria-hidden="true">{{ $proposalLetters[$quote->id] ?? '' }}</span> Proposition {{ $proposalLetters[$quote->id] ?? '' }}{{ $quote->proposal_label ? ' : '.$quote->proposal_label : '' }} · <a href="#propositions">voir les {{ $proposals->count() }} propositions</a></p>
            @endif
            <p class="doc-amount"><strong>{{ Money::format($quote->total_ttc) }}</strong> <span class="muted">{{ $quote->isFranchise() ? '' : 'TTC' }}{{ $quote->title ? ($quote->isFranchise() ? '' : ' · ').$quote->title : '' }}</span></p>
            <p>
                @include('quotes._status')
                @if ($quote->client)
                    <a href="{{ route('clients.show', $quote->client) }}">{{ $quote->client->displayName() }}</a>
                @endif
                @if ($quote->creator && $quote->created_by !== auth()->id())<span class="muted small">· fait par {{ $quote->creator->name }}</span>@endif
            </p>
        </div>
    </div>

    @error('send')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror

    @if ($quote->follow_up_count && $quote->status === 'sent')
        <div class="alert alert-info">Relancé automatiquement {{ $quote->follow_up_count }} fois par email (dernière relance le {{ $quote->last_follow_up_at?->format('d/m/Y') }}).</div>
    @endif

    @if ($quote->replacedBy)
        <div class="alert alert-warning">Ce devis a été remplacé par le devis <a href="{{ route('quotes.show', $quote->replacedBy) }}">{{ $quote->replacedBy->displayNumber() }}</a>.</div>
    @endif
    @if ($quote->replaces && $quote->isDraft() && $quote->replaces->status === 'accepted')
        <div class="alert alert-warning" role="alert">
            Le client a accepté le devis <a href="{{ route('quotes.show', $quote->replaces) }}">{{ $quote->replaces->displayNumber() }}</a> entre-temps : cette nouvelle version ne peut plus le remplacer. Mettez-la à la corbeille, ou dupliquez-la pour en faire un devis séparé.
        </div>
    @elseif ($quote->replaces)
        <div class="alert alert-info">
            Nouvelle version du devis <a href="{{ route('quotes.show', $quote->replaces) }}">{{ $quote->replaces->displayNumber() }}</a>{{ $quote->isDraft() ? ' : il sera marqué « remplacé » à l\'envoi de celui-ci.' : '.' }}
        </div>
    @endif
    @if ($quote->urgent_confirmed_at)
        <div class="alert alert-info">Intervention urgente confirmée par {{ $quote->urgent_signed_name }} {{ $quote->urgent_confirmed_on_site ? 'sur place' : 'en ligne' }} le {{ $quote->urgent_confirmed_at->format('d/m/Y à H:i') }} : « {{ $quote->urgent_reason }} ». Paiement possible sans attendre 7 jours.
            <a href="{{ route('quotes.urgent-signature', $quote) }}" target="_blank" rel="noopener">Voir sa signature</a></div>
    @elseif ($quote->urgent_repair)
        <div class="alert alert-info">Réparation urgente demandée par le client : paiement possible sans attendre 7 jours (mention imprimée sur le devis).</div>
    @endif
    @if ($quote->canConfirmUrgent())
        <div class="card" id="urgence">
            <div class="card-head"><h2><x-icon name="lightning" class="card-title-icon" /> Intervention urgente ?</h2></div>
            <p class="small muted" style="margin-top:0">Devis signé chez le client le {{ $quote->signed_at->format('d/m/Y') }} : paiement possible à partir du {{ $quote->paymentAllowedFrom()->format('d/m/Y') }}.
                Si le client vous a demandé d'intervenir en urgence (fuite, tuiles envolées…), il peut le confirmer en signant : le paiement est alors possible tout de suite.
                Uniquement pour une vraie urgence demandée par le client ; sa confirmation est gardée comme preuve, le devis signé ne change pas.</p>
            <div class="form-actions" style="margin-top:0"><a class="btn btn-secondary" href="{{ route('quotes.urgent', $quote) }}"><x-icon name="phone" /> Le client confirme sur mon téléphone</a></div>
            <div class="copy-field" style="margin-top:.75rem">
                <input type="text" value="{{ $quote->publicUrl() }}/urgence" readonly aria-label="Lien de confirmation pour le client" data-copy-source>
                <button class="btn btn-secondary btn-sm" type="button" data-copy>Copier le lien pour le client</button>
            </div>
        </div>
    @endif
    @if ($quote->status === 'refused' && $quote->refusal_reason)
        <div class="alert alert-error">Motif du refus : {{ $quote->refusal_reason }}</div>
    @endif

    {{-- Actions --}}
    @error('quote')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror
    <div class="action-bar" data-collapse-actions>
        @if ($quote->status !== 'replaced')
            <a class="btn" href="{{ route('emails.create', ['devis' => $quote->id]) }}"><x-icon name="mail" /> Envoyer par email</a>
        @endif
        <a class="btn btn-secondary" href="{{ \App\Http\Controllers\PdfViewerController::link(route('quotes.pdf', $quote), 'Devis '.$quote->displayNumber()) }}"><x-icon name="pdf" /> PDF</a>
        @if ($quote->isDraft() || $quote->canBeSignedOnline())
            <a class="btn" href="{{ route('quotes.on-site', $quote) }}"><x-icon name="signature" /> Faire signer sur place</a>
        @endif
        @if ($quote->isDraft())
            <a class="btn" href="{{ route('quotes.edit', $quote) }}"><x-icon name="edit" /> Modifier</a>
            <form method="POST" action="{{ route('quotes.send', $quote) }}" data-confirm="Marquer ce devis comme envoyé ? Il recevra son numéro définitif. Pour le changer ensuite, « Modifier » en préparera une nouvelle version.">
                @csrf
                <button class="btn btn-secondary" type="submit"><x-icon name="send" /> Marquer comme envoyé</button>
            </form>
        @endif
        @if ($quote->awaitsAnswer())
            <form method="POST" action="{{ route('quotes.accept', $quote) }}" data-confirm="Le client a accepté ce devis ?" id="accept-form">
                @csrf
                <button class="btn" type="submit"><x-icon name="check" /> Accepté</button>
            </form>
            <button class="btn btn-secondary" type="button" data-open-sheet="refuse-dialog"><x-icon name="x" /> Refusé</button>
        @endif
        @if (! $quote->isDraft() && $quote->status !== 'replaced' && ! $quote->invoices()->exists())
            @php $pendingVersion = \App\Models\Quote::query()->where('replaces_id', $quote->id)->where('status', 'draft')->first(); @endphp
            @if ($pendingVersion)
                <a class="btn" href="{{ route('quotes.edit', $pendingVersion) }}"><x-icon name="edit" /> Reprendre la modification</a>
            @else
                <form method="POST" action="{{ route('quotes.revise', $quote) }}"
                    data-confirm="Modifier ce devis ? Une version modifiable est préparée. À l'envoi, elle deviendra {{ app(\App\Services\QuoteService::class)->versionNumber($quote->number) }} et remplacera celui-ci{{ $quote->status === 'accepted' ? ' : le client devra l\'accepter de nouveau' : '' }}.">
                    @csrf
                    <button class="btn" type="submit"><x-icon name="edit" /> Modifier</button>
                </form>
            @endif
        @endif
        @if ($quote->status === 'accepted')
            <a class="btn btn-secondary" href="{{ route('planning.create', ['devis' => $quote->id]) }}"><x-icon name="calendar" /> Planifier</a>
            @if ($quote->status === 'accepted' && auth()->user()->isAdmin())
                <a class="btn btn-secondary" href="{{ route('reports.create', ['type' => 'reception', 'devis' => $quote->id]) }}"><x-icon name="signature" /> Réception des travaux</a>
                <a class="btn btn-secondary" href="{{ route('reports.create', ['type' => 'certificate', 'devis' => $quote->id]) }}"><x-icon name="shield" /> Certificat de travaux</a>
            @endif
        @endif
        @if ($quote->isInvoiceable() && auth()->user()->canOpen('quotes.invoice'))
            <button class="btn" type="button" data-open-sheet="invoice-dialog"><x-icon name="receipt" /> Facturer</button>
        @endif
        @if ($quote->status === 'accepted' && auth()->user()->canOpen('payments.requests.create'))
            <a class="btn btn-secondary" href="{{ route('payments.requests.create', ['client' => $quote->client_id]) }}"><x-icon name="wallet" /> Encaisser un montant</a>
        @endif
        @if ($proposals->count() < 2 && ProposalService::canAdd($quote, $proposals))
            <button class="btn btn-secondary" type="button" data-open-sheet="proposal-dialog"><x-icon name="files" /> Autre proposition</button>
        @endif
        <button class="btn btn-secondary" type="button" data-open-sheet="duplicate-dialog"><x-icon name="copy" /> Dupliquer</button>
        @php $invoiced = $quote->invoices->whereIn('status', ['draft', ...\App\Models\Invoice::ISSUED])->isNotEmpty(); @endphp
        @if ($invoiced)
            <button class="btn btn-secondary" type="button" data-open-sheet="delete-blocked"><x-icon name="trash" /> Supprimer</button>
        @else
            <form method="POST" action="{{ route('quotes.destroy', $quote) }}"
                data-confirm="{{ $quote->isDraft() ? 'Mettre ce brouillon à la corbeille ?' : 'Supprimer le devis '.$quote->number.' ? Il reste récupérable 30 jours dans la corbeille.' }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-secondary" type="submit"><x-icon name="trash" /> Supprimer</button>
            </form>
        @endif
    </div>

    @if ($invoiced)
        <dialog class="sheet" id="delete-blocked" aria-labelledby="delete-blocked-title">
            <div class="card-head">
                <h2 id="delete-blocked-title">Supprimer le devis</h2>
                <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
            </div>
            <p>Ce devis a des factures. Supprimez d'abord ses factures (bouton « Supprimer » sur chaque facture), puis revenez supprimer le devis.</p>
            <ul class="stat-list">
                @foreach ($quote->invoices->whereIn('status', ['draft', ...\App\Models\Invoice::ISSUED]) as $invoice)
                    <li>@if (auth()->user()->canOpen('invoices.show'))<a href="{{ route('invoices.show', $invoice) }}">{{ $invoice->kindLabel() }} {{ $invoice->displayNumber() }}</a>@else{{ $invoice->kindLabel() }} {{ $invoice->displayNumber() }}@endif</li>
                @endforeach
            </ul>
        </dialog>
    @endif

    @include('quotes._proposals', ['quote' => $quote, 'group' => $proposals])

    @error('percent')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror

    @if (($quote->status === 'accepted' || $quote->invoices->isNotEmpty()) && auth()->user()->canOpen('invoices.index'))
        @php
            $pay = $quote->paymentSummary();
            $billed = $pay['invoiced'];
        @endphp
        <div class="card">
            <div class="card-head">
                <h2><x-icon name="euro" class="card-title-icon" /> Facturation et règlements</h2>
                <span class="muted small">Facturé {{ Money::format($billed) }} sur {{ Money::format($quote->total_ttc) }}</span>
            </div>
            <ul class="stat-list">
                <li><span>Montant du devis</span><strong>{{ Money::format($pay['total']) }}</strong></li>
                @forelse ($pay['deposits'] as $deposit)
                    <li><span>Acompte reçu <span class="muted small">· {{ $deposit->number }}</span></span><strong>− {{ Money::format($deposit->amount_paid) }}</strong></li>
                @empty
                    <li><span>Acompte reçu</span><strong>{{ Money::format(0) }}</strong></li>
                @endforelse
                @if ($pay['other_paid'] > 0)
                    <li><span>Autres règlements reçus</span><strong>− {{ Money::format($pay['other_paid']) }}</strong></li>
                @endif
                <li class="remaining"><span>Reste à payer</span><strong class="{{ $pay['remaining'] > 0 ? '' : 'text-success' }}">{{ $pay['remaining'] > 0 ? Money::format($pay['remaining']) : 'Soldé' }}</strong></li>
                @if ($pay['remaining'] > 0 && $pay['invoiced'] < max($pay['total'], $pay['invoiced']))
                    <li><span class="muted small">dont pas encore facturé</span><span class="muted small">{{ Money::format(max($pay['total'], $pay['invoiced']) - $pay['invoiced']) }}</span></li>
                @endif
            </ul>
            @if ($quote->invoices->isNotEmpty())<h3 class="small muted" style="margin-top:1rem">Factures du devis</h3>@endif
            <ul class="stat-list">
                @foreach ($quote->invoices as $invoice)
                    <li>
                        @if (auth()->user()->canSee($invoice))<a href="{{ route('invoices.show', $invoice) }}">{{ $invoice->kindLabel() }} {{ $invoice->displayNumber() }}</a>@else<span>{{ $invoice->kindLabel() }} {{ $invoice->displayNumber() }} <span class="muted small">(faite par le gérant)</span></span>@endif
                        <span>@include('invoices._status') <strong>{{ Money::format($invoice->total_ttc) }}</strong></span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Aperçu du devis (la mise en page PDF arrive à la phase 8) --}}
    <article class="doc">
        @include('documents._preview', ['document' => $quote, 'docTitle' => 'Devis '.($quote->number ?? '(brouillon)'), 'meta' => $meta])

        <div class="doc-footer">
            @if ($quote->work_start || $quote->work_duration)
                <p><strong>Travaux :</strong> {{ collect([$quote->work_start ? 'début prévu '.$quote->work_start : null, $quote->work_duration ? 'durée estimée '.$quote->work_duration : null])->filter()->implode(' — ') }}</p>
            @endif
            @if ($quote->payment_terms)<p><strong>Conditions de paiement :</strong> {{ $quote->payment_terms }}</p>@endif
            @if ($quote->notes)<p>{!! nl2br(e($quote->notes)) !!}</p>@endif
            @include('documents._mentions', ['document' => $quote])
        </div>
    </article>

    @unless ($quote->isDraft())
        @include('documents._client-link', ['document' => $quote])
    @endunless

    @if (auth()->user()->isAdmin() && app(\App\Services\JobCostService::class)->isJob($quote))
        @php $jobs = app(\App\Services\JobCostService::class); $job = $jobs->job($jobs->projectForQuote($quote)); @endphp
        <details class="card fold" id="frais" data-fold>
            <summary class="card-head">
                <h2><x-icon name="cart" class="card-title-icon" /> Frais du chantier</h2>
                <span class="badge">Visible par vous seul <x-icon name="chevron-down" class="fold-chevron" /></span>
            </summary>
            @include('expenses._documents', ['job' => $job, 'current' => 'q'.$quote->id])
            @include('expenses._attach', ['job' => $job, 'clientId' => $quote->client_id, 'what' => 'ce devis', 'action' => route('expenses.attach.quote', $quote)])
            @include('expenses._panel', ['job' => $job, 'action' => route('expenses.quote.store', $quote), 'retour' => 'devis'])
        </details>
    @endif

    @include('documents._photos', ['document' => $quote, 'route' => 'quotes.photos'])
    @if (auth()->user()->canOpen('measurements.index'))
        @include('measurements._quote-card', ['quote' => $quote])
    @endif
    @include('documents._attachments', ['document' => $quote])

    @if ($quote->internal_notes)
        <div class="card">
            <h2><x-icon name="lock" class="card-title-icon" /> Notes internes</h2>
            <p class="pre-line" style="margin:0">{{ $quote->internal_notes }}</p>
        </div>
    @endif

    @include('documents._history')

    @if ($quote->invoices->whereIn('status', ['draft', ...\App\Models\Invoice::ISSUED])->isEmpty())
        <form method="POST" action="{{ route('quotes.destroy', $quote) }}"
            data-confirm="{{ $quote->isDraft() ? 'Mettre ce brouillon à la corbeille ?' : 'Supprimer le devis '.$quote->number.($quote->status === 'accepted' ? ' (accepté par le client)' : '').' ? Il reste récupérable 30 jours dans la corbeille.' }}">
            @csrf
            @method('DELETE')
            <div class="form-actions"><button class="btn btn-danger-outline" type="submit"><x-icon name="trash" /> {{ $quote->isDraft() ? 'Mettre le brouillon à la corbeille' : 'Supprimer le devis' }}</button></div>
        </form>
    @endif

    <dialog class="sheet" id="refuse-dialog" aria-labelledby="refuse-title">
        <form method="POST" action="{{ route('quotes.refuse', $quote) }}">
            @csrf
            <div class="card-head">
                <h2 id="refuse-title">Devis refusé</h2>
                <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
            </div>
            <div class="field">
                <label for="refusal_reason">Motif (facultatif)</label>
                <textarea id="refusal_reason" name="refusal_reason" rows="3" placeholder="ex. trop cher, a choisi un autre artisan, reporte les travaux…"></textarea>
            </div>
            @if ($proposals->contains(fn ($p) => $p->id !== $quote->id && in_array($p->status, ProposalService::OPEN, true)))
                <label class="check" style="margin-bottom:.75rem"><input type="checkbox" name="all_proposals" value="1" checked> <span>Le client refuse toutes les propositions de ce travail</span></label>
            @endif
            <div class="form-actions"><button class="btn btn-danger" type="submit">Marquer comme refusé</button></div>
        </form>
    </dialog>

    @if ($quote->isInvoiceable() && auth()->user()->canOpen('quotes.invoice'))
        @php
            $hasPartial = $quote->invoices->whereIn('kind', ['deposit', 'progress'])->whereIn('status', \App\Models\Invoice::ISSUED)->isNotEmpty();
        @endphp
        <dialog class="sheet" id="invoice-dialog" aria-labelledby="invoice-title">
            <form method="POST" action="{{ route('quotes.invoice', $quote) }}">
                @csrf
                <div class="card-head">
                    <h2 id="invoice-title">Facturer le devis</h2>
                    <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
                </div>
                @if (($payFrom = $quote->paymentAllowedFrom()) && $payFrom->isFuture())
                    <p class="alert alert-info small">Devis signé chez le client le {{ $quote->signed_at->format('d/m/Y') }} : vous pouvez facturer dès maintenant. La facture sera payable à partir du <strong>{{ $payFrom->format('d/m/Y') }}</strong> (délai légal de 7 jours), sauf réparation urgente.</p>
                @endif
                <fieldset class="choice-list">
                    <legend class="visually-hidden">Type de facture</legend>
                    <label class="check"><input type="radio" name="kind" value="deposit" @checked(! $hasPartial) data-kind-percent> <span><strong>Acompte</strong><br><span class="small muted">Un pourcentage ou un montant du devis, à la signature.</span></span></label>
                    <label class="check"><input type="radio" name="kind" value="progress" data-kind-percent> <span><strong>Situation de travaux</strong><br><span class="small muted">Un pourcentage ou un montant du devis, selon l'avancement.</span></span></label>
                    <label class="check"><input type="radio" name="kind" value="final" @checked($hasPartial)> <span><strong>Solde</strong><br><span class="small muted">Le devis complet, moins les acomptes et situations déjà facturés.</span></span></label>
                    <label class="check"><input type="radio" name="kind" value="standard"> <span><strong>Facture complète</strong><br><span class="small muted">Tout le devis en une seule facture.</span></span></label>
                </fieldset>
                <div data-percent-field>
                    <fieldset class="mode-choice" data-amount-mode>
                        <legend>Montant à facturer</legend>
                        <label class="check"><input type="radio" name="mode" value="percent" @checked(old('mode', 'percent') !== 'amount')> <span>En %</span></label>
                        <label class="check"><input type="radio" name="mode" value="amount" @checked(old('mode') === 'amount')> <span>En € TTC</span></label>
                    </fieldset>
                    <div class="field" data-mode-field="percent">
                        <label for="invoice_percent">Pourcentage du devis</label>
                        <input id="invoice_percent" type="text" inputmode="decimal" name="percent" value="{{ old('percent', \App\Support\Percent::input((int) $settings->get('documents.deposit_percent', 40) * 100)) }}">
                    </div>
                    <div class="field" data-mode-field="amount">
                        <label for="invoice_amount">Montant TTC</label>
                        <input id="invoice_amount" type="text" inputmode="decimal" name="amount" value="{{ old('amount') }}" placeholder="ex. 1500" aria-describedby="invoice_amount_hint">
                        <p class="hint small muted" id="invoice_amount_hint">Reste à facturer sur ce devis : {{ Money::format(app(\App\Services\InvoiceService::class)->remainingToInvoice($quote)) }}</p>
                    </div>
                </div>
                <div class="form-actions"><button class="btn" type="submit">Préparer la facture</button></div>
            </form>
        </dialog>
    @endif

    <dialog class="sheet" id="duplicate-dialog" aria-labelledby="duplicate-title">
        <form method="POST" action="{{ route('quotes.duplicate', $quote) }}">
            @csrf
            <div class="card-head">
                <h2 id="duplicate-title">Dupliquer le devis</h2>
                <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
            </div>
            <div class="field">
                <label for="duplicate_client">Pour le client</label>
                <select id="duplicate_client" name="client_id">
                    @foreach ($clients as $client)
                        <option value="{{ $client->id }}" @selected($client->id === $quote->client_id)>{{ $client->displayName() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-actions"><button class="btn" type="submit">Créer la copie</button></div>
        </form>
    </dialog>

    @php
        $quick = match (true) {
            $quote->isDraft() => [
                ['Envoyer', 'mail', route('emails.create', ['devis' => $quote->id]), null],
                ['Faire signer', 'signature', route('quotes.on-site', $quote), null],
            ],
            $quote->awaitsAnswer() => array_values(array_filter([
                $quote->canBeSignedOnline() ? ['Faire signer', 'signature', route('quotes.on-site', $quote), null] : null,
                ['Relancer', 'bell', route('emails.create', ['devis' => $quote->id, 'relance' => 1]), null],
                ['Accepté', 'check', null, 'data-quick-submit="accept-form"'],
            ])),
            $quote->status === 'accepted' => array_values(array_filter([
                auth()->user()->canOpen('quotes.invoice') ? ['Facturer', 'receipt', null, 'data-open-sheet="invoice-dialog"'] : null,
                ['Planifier', 'calendar', route('planning.create', ['devis' => $quote->id]), null],
            ])),
            default => [],
        };
    @endphp
    @include('documents._quick-bar', ['actions' => $quick])
@endsection
