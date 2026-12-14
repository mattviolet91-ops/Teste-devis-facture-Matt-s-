@extends('layouts.portal', ['title' => 'Devis '.$quote->number])

@php use App\Support\Money; @endphp

@section('content')
    @php
        $grouped = $proposals->count() > 1;
        $letter = $letters[$quote->id] ?? null;
        $chosen = $grouped ? $proposals->firstWhere('status', 'accepted') : null;
        // Proposition reproposée : le client avait accepté une autre proposition ($previous).
        $previous ??= null;
        $switchProblem ??= null;
        $reopened = $previous !== null;
    @endphp
    <div class="page-head">
        <div>
            <h1>Devis {{ $quote->number }}</h1>
            @if ($grouped)
                <p class="proposal-head"><span class="proposal-letter" aria-hidden="true">{{ $letter }}</span> Proposition {{ $letter }} sur {{ $proposals->count() }}{{ $quote->proposal_label ? ' : '.$quote->proposal_label : '' }}</p>
            @endif
            <p>{{ $quote->title ?: 'Votre devis' }} — {{ Money::format($quote->total_ttc) }}</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('portal.quote.pdf', $quote->public_token) }}" target="_blank" rel="noopener"><x-icon name="pdf" /> Télécharger le PDF</a>
    </div>

    @if ($quote->status === 'not_chosen')
        <div class="card portal-status">
            <h2>Proposition non retenue</h2>
            <p>@if ($chosen)Vous avez {{ $quote->isSigned() ? 'finalement ' : '' }}choisi la <a href="{{ route('portal.quote', $chosen->public_token) }}">proposition {{ $letters[$chosen->id] }}{{ $chosen->proposal_label ? ' : '.$chosen->proposal_label : '' }}</a>.@if ($quote->isSigned()) Ce choix remplace votre accord du {{ $quote->signed_at->format('d/m/Y') }} sur cette proposition-ci.@endif Merci pour votre confiance !@else Une autre proposition a été retenue.@endif</p>
        </div>
    @elseif ($quote->status === 'replaced')
        <div class="card portal-status"><h2>Devis remplacé</h2><p>Une nouvelle version de ce devis vous a été adressée{{ $quote->isSigned() ? ' (vous aviez signé celui-ci le '.$quote->signed_at->format('d/m/Y').')' : '' }}. Utilisez le lien reçu avec la nouvelle version.</p></div>
    @elseif ($quote->isSigned())
        <div class="card portal-status portal-ok">
            <h2><x-icon name="check-circle" /> Devis accepté</h2>
            <p>Accepté et signé par <strong>{{ $quote->signed_name }}</strong> le {{ $quote->signed_at->format('d/m/Y à H:i') }}. Merci pour votre confiance !
                Nous vous recontactons rapidement pour organiser l'intervention.</p>
        </div>
    @elseif ($quote->status === 'accepted')
        <div class="card portal-status portal-ok"><h2><x-icon name="check-circle" /> Devis accepté</h2><p>Merci pour votre confiance.</p></div>
    @elseif ($quote->status === 'refused')
        <div class="card portal-status"><h2>Devis refusé</h2><p>Votre réponse a été enregistrée. N'hésitez pas à nous recontacter.</p></div>
    @elseif (! $quote->canBeSignedOnline())
        <div class="card portal-status"><h2>Devis expiré</h2><p>La validité de ce devis est dépassée. Contactez-nous pour une mise à jour.</p></div>
    @endif

    @if ($reopened)
        <div class="card portal-status" id="changer">
            <h2>Vous préférez cette proposition ?</h2>
            <p>Vous aviez accepté la <a href="{{ route('portal.quote', $previous->public_token) }}">proposition {{ $letters[$previous->id] ?? '' }}{{ $previous->proposal_label ? ' : '.$previous->proposal_label : '' }}</a>{{ $previous->accepted_at ? ' le '.$previous->accepted_at->format('d/m/Y') : '' }}.
                Si vous acceptez celle-ci, elle remplacera votre choix ; sinon, rien ne change.</p>
            @if ($switchProblem)
                <p class="small">Cette proposition ne peut pas être acceptée en ligne pour le moment : contactez-nous.</p>
            @endif
            <form method="POST" action="{{ route('portal.quote.keep', $quote->public_token) }}">
                @csrf
                <button class="btn btn-secondary" type="submit">Je garde la proposition {{ $letters[$previous->id] ?? '' }}</button>
            </form>
        </div>
    @endif

    @if ($grouped)
        <div class="card" id="propositions">
            <h2>Nos propositions pour ces travaux</h2>
            <p class="muted small" style="margin-top:0">@if ($chosen)Vous avez choisi la proposition {{ $letters[$chosen->id] }}.@else Nous vous proposons {{ $proposals->count() }} façons de réaliser ces travaux. Comparez-les, puis acceptez celle qui vous convient : une seule est à accepter.@endif</p>
            <ul class="proposal-cards">
                @foreach ($proposals as $p)
                    <li>
                        <a class="proposal-card {{ $p->id === $quote->id ? 'is-current' : '' }} {{ $p->status === 'accepted' ? 'is-chosen' : '' }}" href="{{ route('portal.quote', $p->public_token) }}" @if ($p->id === $quote->id) aria-current="page" @endif>
                            <span class="proposal-letter" aria-hidden="true">{{ $letters[$p->id] }}</span>
                            <span class="proposal-card-main">
                                <strong>{{ $p->proposal_label ?: 'Proposition '.$letters[$p->id] }}</strong>
                                <span class="small muted"><span class="proposal-number">{{ $p->number }}</span>@if ($p->work_duration) · durée {{ $p->work_duration }}@endif</span>
                            </span>
                            <span class="proposal-card-meta">
                                <strong>{{ Money::format($p->total_ttc) }}</strong>
                                <span class="small {{ $p->status === 'accepted' ? 'text-success' : 'muted' }}">{{ match ($p->status) { 'accepted' => 'Choisie', 'not_chosen' => 'Non retenue', 'refused' => 'Refusée', 'expired' => 'Expirée', default => $p->id === $quote->id ? 'Affichée ci-dessous' : 'Voir le détail' } }}</span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Devis accepté : ce qui a déjà été réglé et ce qu'il reste à payer. --}}
    @if ($quote->status === 'accepted')
        @php $pay = $quote->paymentSummary(); @endphp
        <div class="card">
            <h2>Règlement</h2>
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
                <li class="remaining"><span>Reste à payer</span><strong class="{{ $pay['remaining'] > 0 ? '' : 'text-success' }}">{{ $pay['remaining'] > 0 ? Money::format($pay['remaining']) : 'Tout est réglé, merci !' }}</strong></li>
            </ul>
            @foreach ($pay['open'] as $invoice)
                <p class="small" style="margin:.5rem 0 0">{{ $invoice->kindLabel() }} {{ $invoice->number }} : reste {{ Money::format($invoice->balance()) }}
                    — <a href="{{ route('portal.invoice', $invoice->public_token) }}">voir et régler la facture</a></p>
            @endforeach
            @if ($pay['remaining'] > 0 && $pay['open']->isEmpty())
                <p class="small muted" style="margin:.5rem 0 0">Les prochaines factures vous seront envoyées au fil des travaux.</p>
            @endif
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-error" role="alert"><ul class="error-list">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif

    <article class="doc">
        @include('documents._preview', [
            'document' => $quote,
            'docTitle' => 'Devis '.$quote->number,
            'meta' => array_filter(['Émis le '.$quote->issue_date?->format('d/m/Y'), $quote->valid_until ? 'Valable jusqu\'au '.$quote->valid_until->format('d/m/Y') : null]),
        ])
        <div class="doc-footer">
            @if ($quote->work_start || $quote->work_duration)
                <p><strong>Travaux :</strong> {{ collect([$quote->work_start ? 'début prévu '.$quote->work_start : null, $quote->work_duration ? 'durée estimée '.$quote->work_duration : null])->filter()->implode(' — ') }}</p>
            @endif
            @if ($quote->payment_terms)<p><strong>Conditions de paiement :</strong> {{ $quote->payment_terms }}</p>@endif
            @if ($quote->notes)<p>{!! nl2br(e($quote->notes)) !!}</p>@endif
            @include('documents._mentions', ['document' => $quote])
            <p class="small">Conditions générales de vente et mentions complètes : voir le PDF.</p>
        </div>
    </article>

    @include('portal._photos-documents', ['document' => $quote])

    @if ($quote->canBeSignedOnline() && ! $quote->isSigned())
        @unless ($switchProblem)
        <form method="POST" action="{{ route('portal.quote.sign', $quote->public_token) }}" class="card" id="accepter" data-signature-form>
            @csrf
            <h2>{{ $grouped ? 'Accepter la proposition '.$letter : 'Accepter le devis' }}</h2>
            <p class="muted small">Montant : <strong>{{ Money::format($quote->total_ttc) }}</strong>. Votre signature électronique a la même valeur qu'une signature sur papier.
                La date, l'heure et l'adresse IP de connexion sont enregistrées.</p>
            <div class="field">
                <label for="name">Nom et prénom *</label>
                <input id="name" type="text" name="name" value="{{ old('name', $quote->client?->contactName() ?: $quote->client?->displayName()) }}" required maxlength="160" autocomplete="name">
            </div>
            <div class="field">
                <label>Signature *</label>
                <div class="signature-pad"><canvas data-signature-canvas aria-label="Zone de signature"></canvas></div>
                <button type="button" class="btn btn-secondary btn-sm" data-signature-clear>Effacer</button>
                <input type="hidden" name="signature" data-signature-input>
            </div>
            <label class="check"><input type="checkbox" name="agree" value="1" required>
                <span><strong>Bon pour accord.</strong> J'accepte le devis n° {{ $quote->number }}{{ $grouped ? ' (proposition '.$letter.($quote->proposal_label ? ' : '.$quote->proposal_label : '').')' : '' }} et les conditions générales de vente.</span></label>
            @if ($reopened)
                <p class="small muted">La proposition {{ $letters[$previous->id] ?? '' }} que vous aviez acceptée sera alors marquée « non retenue ».</p>
            @elseif ($grouped)
                <p class="small muted">Les autres propositions seront automatiquement marquées « non retenues ».</p>
            @endif
            <div class="form-actions"><button class="btn" type="submit"><x-icon name="check" /> {{ $grouped ? 'J\'accepte la proposition '.$letter : 'J\'accepte le devis' }}</button></div>
        </form>
        @endunless

        <details class="card">
            <summary><strong>Demander une modification</strong></summary>
            <form method="POST" action="{{ route('portal.quote.change', $quote->public_token) }}" style="margin-top:.75rem">
                @csrf
                <div class="field">
                    <label for="change">Votre demande</label>
                    <textarea id="change" name="comment" rows="4" required maxlength="2000" placeholder="ex. Pouvez-vous ajouter le nettoyage des gouttières ?"></textarea>
                </div>
                <div class="form-actions"><button class="btn btn-secondary" type="submit">Envoyer ma demande</button></div>
            </form>
        </details>

        @unless ($reopened)
        <details class="card">
            <summary><strong>{{ $grouped ? 'Refuser toutes les propositions' : 'Refuser le devis' }}</strong></summary>
            <form method="POST" action="{{ route('portal.quote.refuse', $quote->public_token) }}" style="margin-top:.75rem" data-confirm="{{ $grouped ? 'Confirmer le refus de toutes les propositions ?' : 'Confirmer le refus de ce devis ?' }}">
                @csrf
                <div class="field">
                    <label for="refuse">Motif (facultatif)</label>
                    <textarea id="refuse" name="comment" rows="3" maxlength="2000"></textarea>
                </div>
                <div class="form-actions"><button class="btn btn-danger-outline" type="submit">{{ $grouped ? 'Refuser toutes les propositions' : 'Refuser le devis' }}</button></div>
            </form>
        </details>
        @endunless
    @endif

    <script src="{{ asset('js/signature.js') }}?v={{ filemtime(public_path('js/signature.js')) }}" defer></script>
@endsection
