@extends('layouts.portal', ['title' => 'Signature du devis'])

@php
    use App\Services\ProposalService;
    use App\Support\Money;
    // Plusieurs propositions pour le même travail : le client signe celle qu'il choisit.
    $group = $quote->proposals();
    $letters = ProposalService::letters($group);
    $letter = $group->count() > 1 ? ($letters[$quote->id] ?? null) : null;
    $others = $letter ? $group->filter(fn ($p) => $p->id !== $quote->id && (($p->isDraft() && ! $p->replaces_id) || $p->canBeSignedOnline())) : collect();
    // Le client avait accepté une autre proposition : celle-ci la remplacera.
    $previous = $letter && ! $quote->isDraft() ? ProposalService::chosen($quote) : null;
@endphp

{{-- Écran tendu au client pendant le rendez-vous : pas de menu de gestion. --}}
@section('content')
    <p><a class="small" href="{{ route('quotes.show', $quote) }}">← Retour au devis (réservé à l'entreprise)</a></p>

    <div class="page-head">
        <div>
            <h1>Devis {{ $quote->number ?? '' }}</h1>
            @if ($letter)
                <p class="proposal-head"><span class="proposal-letter" aria-hidden="true">{{ $letter }}</span> Proposition {{ $letter }} sur {{ $group->count() }}{{ $quote->proposal_label ? ' : '.$quote->proposal_label : '' }}</p>
            @endif
            <p>{{ $quote->title ?: 'Votre devis' }} — {{ Money::format($quote->total_ttc) }}</p>
        </div>
    </div>

    @if ($others->isNotEmpty())
        <div class="card">
            <h2>Une autre proposition vous convient mieux ?</h2>
            <ul class="list proposal-list">
                @foreach ($others as $p)
                    <li>
                        <a class="list-item" href="{{ route('quotes.on-site', $p) }}">
                            <span class="proposal-letter" aria-hidden="true">{{ $letters[$p->id] }}</span>
                            <span class="list-main"><strong>{{ $p->proposal_label ?: 'Proposition '.$letters[$p->id] }}</strong></span>
                            <span class="list-meta"><strong class="amount">{{ Money::format($p->total_ttc) }}</strong></span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($errors->any())
        <div class="alert alert-error" role="alert"><ul class="error-list">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
    @endif

    <details class="card">
        <summary><strong>Voir le détail du devis</strong></summary>
        <article class="doc" style="margin-top:.75rem">
            @include('documents._preview', [
                'document' => $quote,
                'docTitle' => 'Devis '.($quote->number ?? ''),
                'meta' => array_filter([$quote->issue_date ? 'Émis le '.$quote->issue_date->format('d/m/Y') : 'Émis le '.today()->format('d/m/Y')]),
            ])
            <div class="doc-footer">
                @if ($quote->payment_terms)<p><strong>Conditions de paiement :</strong> {{ $quote->payment_terms }}</p>@endif
                @if ($quote->notes)<p>{!! nl2br(e($quote->notes)) !!}</p>@endif
                @include('documents._mentions', ['document' => $quote])
            </div>
        </article>
    </details>

    <form method="POST" action="{{ route('quotes.on-site.sign', $quote) }}" class="card" data-signature-form>
        @csrf
        <h2>{{ $letter ? 'Accepter la proposition '.$letter : 'Accepter le devis' }}</h2>
        <p class="muted small">Montant : <strong>{{ Money::format($quote->total_ttc) }}</strong>. Votre signature électronique a la même valeur qu'une signature sur papier.
            La date et l'heure sont enregistrées. Vous recevrez une copie du devis signé.@if ($previous) Elle remplace la proposition {{ $letters[$previous->id] ?? '' }} acceptée le {{ $previous->accepted_at?->format('d/m/Y') }}.@elseif ($letter) Les autres propositions seront marquées « non retenues ».@endif</p>
        <div class="field">
            <label for="name">Nom et prénom *</label>
            <input id="name" type="text" name="name" value="{{ old('name', $quote->client?->contactName() ?: $quote->client?->displayName()) }}" required maxlength="160" autocomplete="off">
        </div>
        <div class="field">
            <label>Signature *</label>
            <div class="signature-pad"><canvas data-signature-canvas aria-label="Zone de signature"></canvas></div>
            <button type="button" class="btn btn-secondary btn-sm" data-signature-clear>Effacer</button>
            <input type="hidden" name="signature" data-signature-input>
        </div>
        <label class="check"><input type="checkbox" name="agree" value="1" required>
            <span><strong>Bon pour accord.</strong> J'accepte le devis{{ $quote->number ? ' n° '.$quote->number : '' }} et les conditions générales de vente.</span></label>
        <div class="form-actions"><button class="btn" type="submit"><x-icon name="check" /> {{ $letter ? 'J\'accepte la proposition '.$letter : 'J\'accepte le devis' }}</button></div>
    </form>

    <script src="{{ asset('js/signature.js') }}?v={{ filemtime(public_path('js/signature.js')) }}" defer></script>
@endsection
