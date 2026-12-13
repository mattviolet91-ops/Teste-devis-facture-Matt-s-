@extends('layouts.app', ['title' => 'Liste de matériaux'])

@php
    use App\Services\MeasurementCalculator as Calc;
    $firstSupplier = $suppliers[0]['email'] ?? '';
    $message = $text."\n\nMerci de nous confirmer la disponibilité et le délai de livraison.\n\nCordialement,\n".$company;
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Liste de matériaux</h1>
            <p><a href="{{ route('measurements.show', $measurement) }}">{{ $measurement->title }}</a> · à envoyer au fournisseur (sans prix, options exclues).</p>
        </div>
    </div>

    @include('documents._errors')

    <div class="action-bar" data-order-page>
        <a class="btn" href="{{ \App\Http\Controllers\PdfViewerController::link(route('measurements.order.pdf', $measurement), 'Matériaux — '.$measurement->title) }}"><x-icon name="pdf" /> PDF</a>
        <button class="btn btn-secondary" type="button" data-order-copy><x-icon name="copy" /> Copier la liste</button>
        <button class="btn btn-secondary" type="button" data-order-share hidden><x-icon name="send" /> Partager</button>
        @if ($materials)
            <button class="btn btn-secondary" type="button" data-open-sheet="supplier-dialog"><x-icon name="mail" /> Envoyer au fournisseur</button>
        @endif
    </div>
    <p class="small" data-order-status role="status" aria-live="polite"></p>

    <div class="card">
        @if ($materials)
            <ul class="stat-list measure-materials">
                @foreach ($materials as $m)
                    <li>
                        <span>{{ $m['name'] }}
                            @if ($m['sheets'])<br><span class="muted small">{{ Calc::format($m['quantity']) }} m², coupées sur mesure</span>
                            @elseif ($m['packs'] !== null)<br><span class="muted small">{{ Calc::format($m['quantity']) }} {{ $m['unit'] }} nécessaires</span>@endif
                        </span>
                        <strong>
                            @if ($m['sheets'])
                                {!! collect($m['sheets'])->map(fn ($s) => e($s['count'].' plaque'.($s['count'] > 1 ? 's' : '').' de '.Calc::format($s['length']).' m'))->implode('<br>') !!}
                            @elseif ($m['packs'] !== null)
                                {{ \App\Support\MeasurementQuote::packText($m) }}
                            @else
                                {{ Calc::format($m['quantity']) }} {{ $m['unit'] }}
                            @endif
                        </strong>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="muted">Aucun matériau choisi : cochez des matériaux dans le métré (bouton « Modifier »).</p>
        @endif
    </div>

    <label class="visually-hidden" for="order-text">Texte de la liste</label>
    <textarea id="order-text" class="order-text" rows="10" readonly data-order-text hidden>{{ $text }}</textarea>

    @if ($materials)
        <dialog class="sheet sheet-tall" id="supplier-dialog" aria-labelledby="supplier-title">
            <form method="POST" action="{{ route('measurements.order.send', $measurement) }}">
                @csrf
                <div class="card-head">
                    <h2 id="supplier-title">Envoyer la liste au fournisseur</h2>
                    <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
                </div>
                @unless ($measurement->client)
                    <p class="alert alert-info small">Choisissez d'abord le client du métré (bouton « Modifier ») : l'envoi est rangé dans son historique.</p>
                @endunless
                <div class="form-grid">
                    @if ($suppliers)
                        <div class="field">
                            <label for="supplier-select">Fournisseur</label>
                            <select id="supplier-select" data-supplier-select>
                                @foreach ($suppliers as $supplier)
                                    <option value="{{ $supplier['email'] }}" @selected(old('to', $firstSupplier) === $supplier['email'])>{{ $supplier['name'] }}{{ $supplier['name'] !== $supplier['email'] ? ' — '.$supplier['email'] : '' }}</option>
                                @endforeach
                                <option value="">Autre adresse…</option>
                            </select>
                        </div>
                    @endif
                    <div class="field">
                        <label for="supplier-to">Adresse email du fournisseur</label>
                        <input id="supplier-to" type="email" name="to" value="{{ old('to', $firstSupplier) }}" required maxlength="160" autocomplete="email" data-supplier-email placeholder="ex. agence@fournisseur.fr">
                    </div>
                    <div class="field">
                        <label for="supplier-message">Message</label>
                        <textarea id="supplier-message" name="message" rows="12" required maxlength="5000">{{ old('message', $message) }}</textarea>
                    </div>
                </div>
                <p class="small muted">La liste est jointe en PDF (sans prix). L'email part seulement quand vous appuyez sur « Envoyer », et une copie est rangée dans l'historique du client.</p>
                @if (auth()->user()->isAdmin())
                    <p class="small muted">Vos fournisseurs habituels : <a href="{{ route('settings.materials') }}#fournisseurs">Réglages → Matériaux</a>.</p>
                @endif
                <div class="form-actions"><button class="btn" type="submit" @disabled(! $measurement->client)><x-icon name="send" /> Envoyer</button></div>
            </form>
        </dialog>
    @endif
    <script src="{{ asset('js/measure.js') }}?v={{ filemtime(public_path('js/measure.js')) }}" defer></script>
@endsection
