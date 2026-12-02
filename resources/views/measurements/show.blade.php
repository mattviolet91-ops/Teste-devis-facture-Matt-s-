@extends('layouts.app', ['title' => 'Métré'])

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
        <form method="POST" action="{{ route('measurements.quote', $measurement) }}">
            @csrf
            <button class="btn" type="submit"><x-icon name="file" /> Créer un devis depuis ce métré</button>
        </form>
        <a class="btn btn-secondary" href="{{ route('measurements.edit', $measurement) }}"><x-icon name="file" /> Modifier</a>
        <form method="POST" action="{{ route('measurements.destroy', $measurement) }}" data-confirm="Supprimer ce métré ?">
            @csrf
            @method('DELETE')
            <button class="btn btn-secondary" type="submit"><x-icon name="trash" /> Supprimer</button>
        </form>
    </div>

    <div class="card measure-result-card">
        <div class="card-head"><h2>Résultat</h2></div>
        @include('measurements._result', ['result' => $result])
        @if ($result['lengths'])
            <details class="measure-detail">
                <summary>Détail des longueurs</summary>
                <ul class="stat-list">
                    @foreach ($result['lengths'] as $l)
                        <li><span>{{ $l['type_label'] }}{{ $l['label'] !== '' ? ' — '.$l['label'] : '' }}</span><strong>{{ rtrim(rtrim(number_format($l['total'], 2, ',', "\u{202F}"), '0'), ',') ?: '0' }} ml</strong></li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>
    <p class="small muted">Le devis reprend une ligne par matériau, avec la quantité calculée (en conditionnements quand il y en a). Les prix viennent de votre catalogue pour les matériaux qui y sont reliés ; vérifiez et ajoutez la main d'œuvre avant l'envoi.</p>
@endsection
