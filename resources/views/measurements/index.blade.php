@extends('layouts.app', ['title' => 'Métrés'])

@section('content')
    <div class="page-head">
        <div>
            <h1>Métrés</h1>
            <p>Surfaces de toiture, pignons, façades, longueurs, et calcul des matériaux (tuiles, peinture, gouttières…).</p>
        </div>
        <a class="btn" href="{{ route('measurements.create') }}"><x-icon name="plus" /> Nouveau métré</a>
    </div>

    @if ($fixes->isNotEmpty())
        <div class="alert alert-warning roof-fixes">
            @if ($fixes->count() > 1)
                <strong>{{ $fixes->count() }} métrés à corriger</strong>
                <p>Faits avec « Modèle de toiture » avant le 30 décembre 2026, quand trois modèles comptaient faux. Ouvrez-les pour voir la correction : rien ne change sans vous.</p>
            @else
                <strong>Un métré à corriger</strong>
                <p>Fait avec « Modèle de toiture » avant le 30 décembre 2026, quand trois modèles comptaient faux. Ouvrez-le pour voir la correction : rien ne change sans vous.</p>
            @endif
            <ul>
                @foreach ($fixes->take(10) as $row)
                    <li><a href="{{ route('measurements.show', $row['measurement']) }}">{{ $row['measurement']->title }}</a></li>
                @endforeach
            </ul>
            @if ($fixes->count() > 10)
                <p>Les autres portent le repère « À corriger » dans la liste.</p>
            @endif
        </div>
    @endif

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
                            @if ($fixes->has($measurement->id))<span class="badge badge-warning list-badge">{{ $fixes[$measurement->id]['ask'] ? 'À vérifier' : 'À corriger' }}</span>@endif
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        {{ $measurements->links() }}
    @endif
@endsection
