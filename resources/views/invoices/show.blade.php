@extends('layouts.app', ['title' => $invoice->fullTitle()])

@php
    use App\Support\Money;

    $meta = [];
    if ($invoice->issue_date) {
        $meta[] = 'Émis'.($invoice->isCredit() ? '' : 'e').' le '.$invoice->issue_date->format('d/m/Y');
    }
    if (! $invoice->isCredit()) {
        $meta[] = $invoice->due_days === 0
            ? 'Payable à réception'
            : ($invoice->due_date ? 'À payer avant le '.$invoice->due_date->format('d/m/Y') : 'Payable sous '.$invoice->due_days.' jours');
    }
    if ($invoice->quote?->number) {
        $meta[] = 'Devis n° '.$invoice->quote->number;
    }
    if ($invoice->cancels) {
        $meta[] = 'Annule la facture n° '.$invoice->cancels->number;
    }
    if ($invoice->corrects) {
        $meta[] = 'Remplace la facture n° '.$invoice->corrects->number;
    }
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $invoice->kindLabel() }} {{ $invoice->displayNumber() }}</h1>
            <p class="doc-amount"><strong>{{ $invoice->isCredit() ? '− ' : '' }}{{ \App\Support\Money::format($invoice->total_ttc) }}</strong> <span class="muted">{{ $invoice->isFranchise() ? '' : 'TTC' }}@if (! $invoice->isCredit() && ! $invoice->isDraft() && $invoice->balance() > 0 && $invoice->balance() < $invoice->total_ttc){{ $invoice->isFranchise() ? '' : ' · ' }}reste {{ \App\Support\Money::format($invoice->balance()) }}@endif</span></p>
            <p>
                @include('invoices._status')
                @if ($invoice->client)
                    <a href="{{ route('clients.show', $invoice->client) }}">{{ $invoice->client->displayName() }}</a>
                @endif
            </p>
        </div>
    </div>

    @error('send')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror

    @if ($invoice->status === 'cancelled')
        <div class="alert alert-warning">
            Facture annulée
            @if ($invoice->creditNote) par l'avoir <a href="{{ route('invoices.show', $invoice->creditNote) }}">{{ $invoice->creditNote->number }}</a>@endif
            @if ($invoice->correction) — facture corrigée : <a href="{{ route('invoices.show', $invoice->correction) }}">{{ $invoice->correction->displayNumber() }}</a>@endif.
        </div>
    @endif
    @if ($invoice->cancels)
        <div class="alert alert-info">Cet avoir annule la facture <a href="{{ route('invoices.show', $invoice->cancels) }}">{{ $invoice->cancels->number }}</a>.</div>
    @endif
    @if ($invoice->corrects && $invoice->isDraft())
        <div class="alert alert-info">Correction de la facture <a href="{{ route('invoices.show', $invoice->corrects) }}">{{ $invoice->corrects->number }}</a> (annulée par avoir) : un nouveau numéro sera attribué à l'envoi.</div>
    @endif
    @if ($invoice->isOverdue())
        <div class="alert alert-error">Échéance dépassée depuis le {{ $invoice->due_date->format('d/m/Y') }}.</div>
    @endif
    @foreach ($problems as $problem)
        <div class="alert alert-warning">{{ $problem }}</div>
    @endforeach

    <div class="action-bar" data-collapse-actions>
        @if ($invoice->status !== 'cancelled' && ($problems ?? []) === [])
            <a class="btn" href="{{ route('emails.create', ['facture' => $invoice->id]) }}"><x-icon name="mail" /> Envoyer par email</a>
        @endif
        <a class="btn btn-secondary" href="{{ \App\Http\Controllers\PdfViewerController::link(route('invoices.pdf', $invoice), $invoice->kindLabel().' '.$invoice->displayNumber()) }}"><x-icon name="pdf" /> PDF</a>
        @unless ($invoice->isDraft())
            <form method="POST" action="{{ route('invoices.pdf.refresh', $invoice) }}">
                @csrf
                <button class="btn btn-secondary" type="submit"><x-icon name="pdf" /> Mettre à jour le PDF</button>
            </form>
        @endunless
        @if ($invoice->isDraft() && ! $invoice->isCredit())
            <a class="btn" href="{{ route('invoices.edit', $invoice) }}"><x-icon name="edit" /> Modifier</a>
            <form method="POST" action="{{ route('invoices.send', $invoice) }}" data-confirm="Marquer cette facture comme envoyée ? Elle recevra son numéro définitif et ne sera plus modifiable directement.">
                @csrf
                <button class="btn btn-secondary" type="submit"><x-icon name="send" /> Marquer comme envoyée</button>
            </form>
        @endif
        @if (! $invoice->isCredit() && auth()->user()->isAdmin())
            <a class="btn btn-secondary" href="#ajouter"><x-icon name="cart" /> Frais</a>
        @endif
        @if ($invoice->acceptsPayments() && auth()->user()->canOpen('reminders.show'))
            <a class="btn btn-secondary" href="{{ route('reminders.show', $invoice) }}"><x-icon name="send" /> Relancer{{ $invoice->reminder_count ? ' ('.$invoice->reminder_count.')' : '' }}</a>
        @endif
        @if (session('thank') && $invoice->client?->email && auth()->user()->canOpen('payments.store'))
            <a class="btn btn-secondary" href="{{ route('emails.create', ['facture' => $invoice->id, 'modele' => 'merci']) }}"><x-icon name="mail" /> Envoyer un remerciement</a>
        @endif
        @if ($invoice->status === 'paid' && $invoice->client && $settings->get('reviews.google_url') && auth()->user()->canOpen('reviews.store'))
            <form method="POST" action="{{ route('reviews.store', $invoice) }}">
                @csrf
                <button class="btn btn-secondary" type="submit"><x-icon name="star" /> Demander un avis Google</button>
            </form>
        @endif
        @if ($invoice->isCorrectable() && auth()->user()->canOpen('invoices.correct'))
            <form method="POST" action="{{ route('invoices.correct', $invoice) }}" data-confirm="Modifier cette facture ? Un avoir sera émis pour l'annuler (obligation légale) et une copie modifiable sera préparée ; elle recevra un nouveau numéro à l'envoi.">
                @csrf
                <button class="btn" type="submit"><x-icon name="edit" /> Modifier</button>
            </form>
        @endif
        @if ($invoice->isCancellable() && auth()->user()->canOpen('invoices.cancel'))
            <button class="btn btn-secondary" type="button" data-open-sheet="cancel-dialog"><x-icon name="trash" /> Supprimer</button>
        @endif
    </div>

    <article class="doc">
        @include('documents._preview', [
            'document' => $invoice,
            'docTitle' => $invoice->fullTitle(),
            'meta' => $meta,
            'grandLabel' => $invoice->isCredit() ? 'Montant de l\'avoir' : null,
        ])

        <div class="doc-footer">
            @if (! $invoice->isCredit() && $invoice->amount_paid > 0)
                <p><strong>Déjà réglé :</strong> {{ Money::format($invoice->amount_paid) }} — <strong>reste à payer :</strong> {{ Money::format($invoice->balance()) }}</p>
            @endif
            @if (! $invoice->isCredit() && $invoice->payments->isNotEmpty())
                <p><strong>Règlements reçus :</strong>
                    @foreach ($invoice->payments->sortBy('paid_at') as $payment)
                        <br>le {{ $payment->paid_at->format('d/m/Y') }} — {{ $payment->methodLabel() }}@if ($payment->reference) (réf. {{ $payment->reference }})@endif — {{ Money::format($payment->amount) }}
                    @endforeach
                    @if ($invoice->status === 'paid')<br><strong>Facture acquittée le {{ ($invoice->paid_at ?? $invoice->payments->max('paid_at'))->format('d/m/Y') }}</strong>@endif
                </p>
            @endif
            @if ($invoice->work_period)<p><strong>Date des travaux :</strong> {{ $invoice->work_period }}</p>@endif
            @if ($invoice->payment_terms)<p><strong>Conditions de paiement :</strong> {{ $invoice->payment_terms }}</p>@endif
            @if ($invoice->notes)<p>{!! nl2br(e($invoice->notes)) !!}</p>@endif
            @include('documents._mentions', ['document' => $invoice])
        </div>
    </article>

    @if (! $invoice->isDraft() && $invoice->snapshots()->count() > 1)
        <p class="small muted">Le PDF affiché est la dernière version (règlements compris).
            <a href="{{ \App\Http\Controllers\PdfViewerController::link(route('invoices.pdf', ['invoice' => $invoice, 'version' => 'origine']), $invoice->kindLabel().' '.$invoice->displayNumber().' (envoi)') }}">Voir le PDF d'origine, tel qu'envoyé le {{ $invoice->sent_at?->format('d/m/Y') }}</a></p>
    @endif
    @include('payments._card')

    @if (! $invoice->isCredit() && auth()->user()->isAdmin())
        @include('invoices._expenses')
    @endif

    @unless ($invoice->isDraft())
        @include('documents._client-link', ['document' => $invoice])
    @endunless

    @include('documents._photos', ['document' => $invoice, 'route' => 'invoices.photos'])
    @include('documents._attachments', ['document' => $invoice])

    @if ($invoice->internal_notes)
        <div class="card">
            <h2><x-icon name="lock" class="card-title-icon" /> Notes internes</h2>
            <p class="pre-line" style="margin:0">{{ $invoice->internal_notes }}</p>
        </div>
    @endif

    @include('documents._history')

    @if ($invoice->isDraft())
        <form method="POST" action="{{ route('invoices.destroy', $invoice) }}" data-confirm="Mettre ce brouillon à la corbeille ?">
            @csrf
            @method('DELETE')
            <div class="form-actions"><button class="btn btn-danger-outline" type="submit">Mettre le brouillon à la corbeille</button></div>
        </form>
    @endif

    @if ($invoice->isCancellable() && auth()->user()->canOpen('invoices.cancel'))
        <div class="form-actions"><button class="btn btn-danger-outline" type="button" data-open-sheet="cancel-dialog"><x-icon name="trash" /> Supprimer la facture</button></div>

        <dialog class="sheet" id="cancel-dialog" aria-labelledby="cancel-title">
            <form method="POST" action="{{ route('invoices.cancel', $invoice) }}">
                @csrf
                <div class="card-head">
                    <h2 id="cancel-title">Supprimer la facture {{ $invoice->number }}</h2>
                    <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
                </div>
                <p class="small">La loi interdit d'effacer une facture envoyée (numérotation continue, conservation 10 ans).
                    La seule suppression possible est l'<strong>annulation par avoir</strong> : un avoir du même montant ({{ Money::format($invoice->total_ttc) }}) est émis,
                    la facture et son avoir ne comptent plus du tout dans votre chiffre d'affaires ni dans les montants à encaisser, et ils disparaissent de la liste principale (filtre « Annulées »).</p>
                @if ($invoice->amount_paid > 0)
                    <div class="alert alert-warning small">{{ Money::format($invoice->amount_paid) }} ont déjà été réglés sur cette facture : pensez à rembourser le client
                        (ou utilisez plutôt « Modifier » : les paiements passeront sur la facture corrigée).</div>
                @endif
                <div class="field">
                    <label for="reason">Motif (facultatif)</label>
                    <input id="reason" name="reason" type="text" maxlength="300" placeholder="ex. travaux annulés, erreur de client…">
                </div>
                <div class="form-actions"><button class="btn btn-danger" type="submit">Supprimer (annuler par avoir)</button></div>
            </form>
        </dialog>
    @endif

    @php
        $quick = match (true) {
            $invoice->isCredit() || $invoice->status === 'cancelled' => [],
            $invoice->isDraft() => [
                ['Envoyer', 'mail', route('emails.create', ['facture' => $invoice->id]), null],
                ['Modifier', 'edit', route('invoices.edit', $invoice), null],
            ],
            in_array($invoice->status, \App\Models\Invoice::OPEN, true) && auth()->user()->canOpen('payments.store') => [
                ['Encaisser', 'wallet', route('invoices.show', ['invoice' => $invoice, 'encaisser' => 1]).'#paiements', null],
                ['Relancer', 'bell', route('reminders.show', $invoice), null],
            ],
            in_array($invoice->status, \App\Models\Invoice::OPEN, true) => [
                ['Envoyer', 'mail', route('emails.create', ['facture' => $invoice->id]), null],
            ],
            default => [
                ['Envoyer', 'mail', route('emails.create', ['facture' => $invoice->id]), null],
            ],
        };
    @endphp
    @include('documents._quick-bar', ['actions' => $quick])
@endsection
