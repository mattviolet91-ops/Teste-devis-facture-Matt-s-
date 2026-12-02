@extends('layouts.app', ['title' => 'Métré'])

@php
    $hasServices = collect($result['services'])->contains(fn ($s) => $s['quantity'] > 0 && isset($catalog[$s['catalog_item_id']]));
    $hasMaterials = collect($result['materials'])->contains(fn ($m) => $m['quantity'] > 0);
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $measurement->title }}</h1>
            <p>
                @if ($measurement->client)
                    <a href="{{ route('clients.show', $measurement->client) }}">{{ $measurement->client->displayName() }}</a>{{ $measurement->worksite ? ' · '.($measurement->worksite->label ?: $measurement->worksite->city) : '' }}
                @else
                    Sans client
                @endif
                · mis à jour le {{ $measurement->updated_at->format('d/m/Y') }}
            </p>
        </div>
    </div>

    @include('documents._errors')

    <div class="action-bar">
        <button class="btn" type="button" data-open-sheet="quote-dialog"><x-icon name="file" /> Créer un devis</button>
        <a class="btn btn-secondary" href="{{ route('measurements.edit', $measurement) }}"><x-icon name="edit" /> Modifier</a>
        <a class="btn btn-secondary" href="{{ route('measurements.order', $measurement) }}"><x-icon name="truck" /> Liste de commande</a>
        <form method="POST" action="{{ route('measurements.duplicate', $measurement) }}">
            @csrf
            <button class="btn btn-secondary" type="submit"><x-icon name="copy" /> Dupliquer</button>
        </form>
        <form method="POST" action="{{ route('measurements.destroy', $measurement) }}" data-confirm="Supprimer ce métré ?">
            @csrf
            @method('DELETE')
            <button class="btn btn-secondary" type="submit"><x-icon name="trash" /> Supprimer</button>
        </form>
    </div>

    <div class="card measure-result-card">
        <div class="card-head"><h2>Résultat</h2></div>
        @include('measurements._result', ['result' => $result, 'catalog' => $catalog])
        @if ($result['lengths'])
            <details class="measure-detail">
                <summary>Détail des longueurs</summary>
                <ul class="stat-list">
                    @foreach ($result['lengths'] as $l)
                        <li><span>{{ $l['type_label'] }}{{ $l['label'] !== '' ? ' — '.$l['label'] : '' }}</span><strong>{{ \App\Services\MeasurementCalculator::format($l['total']) }} ml</strong></li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>

    <dialog class="sheet" id="quote-dialog" aria-labelledby="quote-dialog-title">
        <form method="POST" action="{{ route('measurements.quote', $measurement) }}">
            @csrf
            <div class="card-head">
                <h2 id="quote-dialog-title">Créer un devis depuis ce métré</h2>
                <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
            </div>
            @unless ($measurement->client_id)
                <p class="alert alert-info small">Choisissez d'abord le client du métré (bouton « Modifier »).</p>
            @endunless
            <fieldset class="choice-list">
                <legend>Que mettre dans le devis ?</legend>
                <input type="hidden" name="with_services" value="0">
                <label class="check"><input type="checkbox" name="with_services" value="1" @checked($hasServices) @disabled(! $hasServices)> <span><strong>Prestations (main d'œuvre)</strong><br><span class="small muted">{{ $hasServices ? 'Quantités du métré, prix de votre bibliothèque.' : 'Aucune prestation choisie dans le métré.' }}</span></span></label>
                <input type="hidden" name="with_materials" value="0">
                <label class="check"><input type="checkbox" name="with_materials" value="1" @checked($hasMaterials) @disabled(! $hasMaterials)> <span><strong>Fournitures (matériaux)</strong><br><span class="small muted">{{ $hasMaterials ? 'Une ligne par matériau ; prix repris de la bibliothèque quand le matériau y est relié.' : 'Aucun matériau choisi dans le métré.' }}</span></span></label>
            </fieldset>
            <p class="small muted">Le détail du calcul est copié dans les notes internes du devis (jamais imprimées).</p>
            <div class="form-actions"><button class="btn" type="submit">Préparer le devis</button></div>
        </form>
    </dialog>
@endsection
