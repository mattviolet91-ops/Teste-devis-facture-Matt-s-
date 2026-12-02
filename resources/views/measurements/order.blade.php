@extends('layouts.app', ['title' => 'Liste de matériaux'])

@php use App\Services\MeasurementCalculator as Calc; @endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Liste de matériaux</h1>
            <p><a href="{{ route('measurements.show', $measurement) }}">{{ $measurement->title }}</a> · à envoyer au fournisseur (sans prix).</p>
        </div>
    </div>

    <div class="action-bar" data-order-page>
        <a class="btn" href="{{ \App\Http\Controllers\PdfViewerController::link(route('measurements.order.pdf', $measurement), 'Matériaux — '.$measurement->title) }}"><x-icon name="file" /> PDF</a>
        <button class="btn btn-secondary" type="button" data-order-copy><x-icon name="copy" /> Copier la liste</button>
        <button class="btn btn-secondary" type="button" data-order-share hidden><x-icon name="send" /> Partager</button>
    </div>
    <p class="small" data-order-status role="status" aria-live="polite"></p>

    <div class="card">
        @if ($materials)
            <ul class="stat-list measure-materials">
                @foreach ($materials as $m)
                    <li>
                        <span>{{ $m['name'] }}<br><span class="muted small">{{ Calc::format($m['quantity']) }} {{ $m['unit'] }} nécessaires</span></span>
                        <strong>{{ $m['packs'] !== null ? $m['packs'].' × '.$m['pack_label'] : Calc::format($m['quantity']).' '.$m['unit'] }}</strong>
                    </li>
                @endforeach
            </ul>
        @else
            <p class="muted">Aucun matériau choisi : cochez des matériaux dans le métré (bouton « Modifier »).</p>
        @endif
    </div>

    <label class="visually-hidden" for="order-text">Texte de la liste</label>
    <textarea id="order-text" class="order-text" rows="10" readonly data-order-text hidden>{{ $text }}</textarea>
    <script src="{{ asset('js/measure.js') }}?v={{ filemtime(public_path('js/measure.js')) }}" defer></script>
@endsection
