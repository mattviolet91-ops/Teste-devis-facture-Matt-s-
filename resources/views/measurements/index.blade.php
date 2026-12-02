@extends('layouts.app', ['title' => 'Métrés'])

@section('content')
    <div class="page-head">
        <div>
            <h1>Métrés</h1>
            <p>Surfaces de toiture, pignons, façades, longueurs, et calcul des matériaux (tuiles, peinture, gouttières…).</p>
        </div>
        <a class="btn" href="{{ route('measurements.create') }}"><x-icon name="plus" /> Nouveau métré</a>
    </div>

    @if ($measurements->isEmpty())
        <div class="card empty"><x-icon name="ruler" /><h2>Aucun métré pour le moment</h2>
            <p class="muted">Saisissez les cotes prises sur place (mètre ou télémètre) : l'application calcule les surfaces et les quantités de matériaux, puis prépare le devis.</p>
            <p><a class="btn" href="{{ route('measurements.create') }}"><x-icon name="plus" /> Nouveau métré</a></p></div>
    @else
        <ul class="list">
            @foreach ($measurements as $measurement)
                <li>
                    <a class="list-item" href="{{ route('measurements.show', $measurement) }}">
                        <x-avatar :client="$measurement->client" />
                        <span class="list-main">
                            <strong>{{ $measurement->title }}</strong>
                            <span class="muted small">{{ $measurement->client?->displayName() ?? 'Sans client' }} · {{ $measurement->updated_at->format('d/m/Y') }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        {{ $measurements->links() }}
    @endif
@endsection
