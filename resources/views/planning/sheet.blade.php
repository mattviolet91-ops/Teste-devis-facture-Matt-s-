@extends('layouts.app', ['title' => 'Fiche chantier'])

{{-- Fiche chantier pour l'équipe : tout ce qu'il faut sur place, sans prix. Données : App\Services\SiteSheet. --}}
@php
    use App\Services\WeatherService;
    $client = $intervention->client;
    $tel = fn (?string $phone) => preg_replace('/[^\d+]/', '', (string) $phone);
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Fiche chantier · {{ $intervention->title }}</h1>
            <p>{{ ucfirst($intervention->whenLabel()) }}@if ($intervention->people()->isNotEmpty()) · {{ $intervention->peopleLabel(auth()->user()) }}@endif</p>
        </div>
    </div>

    <div class="action-bar">
        <a class="btn" href="{{ route('planning.sheet.pdf', $intervention) }}" target="_blank" rel="noopener"><x-icon name="file" /> PDF à imprimer ou envoyer</a>
        <a class="btn btn-secondary" href="{{ route('planning.show', $intervention) }}">Retour au planning</a>
    </div>

    @foreach ($warnings as $warning)
        <p class="alert alert-warning">{{ $warning }}</p>
    @endforeach

    <div class="card">
        <div class="card-head"><h2><x-icon name="map" class="card-title-icon" /> Où et avec qui</h2></div>
        <ul class="stat-list">
            @if ($address)<li><span>Adresse</span><a href="{{ \App\Support\Maps::directions($address) }}" target="_blank" rel="noopener" data-nav="{{ $address }}">{{ $address }}</a></li>@endif
            @if ($intervention->worksite?->contact_name)
                <li><span>Contact sur place</span><span>{{ $intervention->worksite->contact_name }}@if ($intervention->worksite->contact_phone) · <a href="tel:{{ $tel($intervention->worksite->contact_phone) }}">{{ $intervention->worksite->contact_phone }}</a>@endif</span></li>
            @endif
            @if ($client)
                <li><span>Client</span><span>{{ $client->displayName() }}@if ($client->phone) · <a href="tel:{{ $tel($client->phone) }}">{{ $client->phone }}</a>@endif</span></li>
            @endif
        </ul>
        @if ($access)
            <ul class="sheet-list">
                @foreach ($access as $line)<li>{{ $line }}</li>@endforeach
            </ul>
        @endif
    </div>

    @if ($work || $measures)
        <div class="card">
            <div class="card-head"><h2><x-icon name="hammer" class="card-title-icon" /> À faire</h2></div>
            @if ($work)
                <ul class="stat-list">
                    @foreach ($work as $line)<li><span>{{ $line['title'] }}</span><strong>{{ $line['quantity'] }}</strong></li>@endforeach
                </ul>
            @endif
            @if ($measures)
                <h3 class="measure-subtitle">Mesures du métré</h3>
                <ul class="stat-list">
                    @foreach ($measures as [$label, $value])<li><span>{{ $label }}</span><strong>{{ $value }}</strong></li>@endforeach
                </ul>
            @endif
            @if ($difficulty)<p class="small muted">Chantier difficile : {{ implode(', ', $difficulty) }}.</p>@endif
        </div>
    @endif

    @if ($materials || ($scaffold['area'] ?? 0) > 0 || $removal)
        <div class="card">
            <div class="card-head"><h2><x-icon name="truck" class="card-title-icon" /> Matériel à charger</h2></div>
            @if ($materials)
                <ul class="stat-list">
                    @foreach ($materials as [$name, $quantity])<li><span>{{ $name }}</span><strong>{{ $quantity }}</strong></li>@endforeach
                </ul>
            @endif
            @if (($scaffold['area'] ?? 0) > 0)
                <p class="small"><strong>Échafaudage</strong> : {{ \App\Services\MeasurementCalculator::format($scaffold['area']) }} m², {{ \App\Services\MeasurementCalculator::format($scaffold['length']) }} ml de façade.</p>
            @endif
            @if ($removal)
                <p class="small"><strong>Dépose</strong> : {{ mb_strtolower($removal['label']) }}, ≈ {{ \App\Services\MeasurementCalculator::format($removal['weight'] / 1000, 1) }} t ({{ $removal['big_bags'] }} big bag{{ $removal['big_bags'] > 1 ? 's' : '' }} ou {{ $removal['skips'] }} benne{{ $removal['skips'] > 1 ? 's' : '' }} de 8 m³).</p>
            @endif
            @if ($permit)
                <p class="small"><strong>Autorisation de voirie</strong> : {{ \App\Services\RoadPermits::STATES[$permit['state']] ?? 'à demander' }} ({{ implode(', ', $permit['reasons']) }}).</p>
            @endif
        </div>
    @endif

    <div class="card">
        <div class="card-head"><h2><x-icon name="warning" class="card-title-icon" /> Sécurité</h2></div>
        <ul class="sheet-list">
            @foreach ($safety as $line)<li>{{ $line }}</li>@endforeach
        </ul>
    </div>

    @if ($weather)
        <div class="card">
            <div class="card-head"><h2>Météo</h2></div>
            <ul class="stat-list">
                @foreach ($weather as $date => $meteo)
                    <li><span>{{ ucfirst(\Illuminate\Support\Carbon::parse($date)->locale('fr')->isoFormat('dddd D MMMM')) }}</span>
                        <strong>{{ WeatherService::summary($meteo) }}@foreach ($meteo['alerts'] as $alert)<br><span class="badge badge-warning">⚠ {{ $alert }}</span>@endforeach</strong></li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($photos->isNotEmpty())
        <div class="card">
            <div class="card-head"><h2><x-icon name="camera" class="card-title-icon" /> Photos du métré</h2></div>
            <div class="sheet-photos">
                @foreach ($photos as $photo)
                    <a href="{{ route('photos.file', [$photo, 'photo']) }}" target="_blank" rel="noopener"><img src="{{ route('photos.file', [$photo, 'mini']) }}" alt="{{ $photo->caption ?: 'Photo du métré' }}" loading="lazy"></a>
                @endforeach
            </div>
        </div>
    @endif

    @if ($intervention->notes)
        <div class="card">
            <div class="card-head"><h2>Notes</h2></div>
            <p class="pre-line" style="margin:0">{{ $intervention->notes }}</p>
        </div>
    @endif
@endsection
