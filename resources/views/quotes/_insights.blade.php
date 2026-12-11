{{-- Repères avant d'envoyer le devis (jamais imprimés) : prix au m² comparé aux devis acceptés (gérant),
     déclaration préalable et secteur protégé. Attend : $quote. --}}
@php
    use App\Http\Controllers\QuoteController;
    use App\Services\MeasurementCalculator as Calc;
    use App\Services\QuoteInsights;
    use App\Services\UrbanismService;
    use App\Support\Money;
    $insights = app(QuoteInsights::class);
    $perArea = auth()->user()->isAdmin() ? $insights->pricePerArea($quote) : null;
    $permit = $insights->permitReasons($quote);
    $address = QuoteController::worksiteAddress($quote);
    $sector = $address !== '' ? app(UrbanismService::class)->cached($address) : null;
    $zones = $sector['zones'] ?? [];
@endphp
@if ($perArea)
    <div class="card quote-insight" id="prix-m2">
        <div class="card-head">
            <h2><x-icon name="ruler" class="card-title-icon" /> Prix au m² de toiture</h2>
            <span class="badge">Visible par vous seul</span>
        </div>
        <p style="margin:0"><strong>{{ Money::format($perArea['price']) }} HT par m²</strong>
            <span class="muted small">· {{ Calc::format($perArea['area']) }} m² de toiture, {{ $perArea['kind_label'] }}</span></p>
        @if ($perArea['range'])
            @php
                $range = $perArea['range'];
                $span = $range['min'] === $range['max'] ? Money::format($range['min'])
                    : ($range['usual'] ? 'entre '.Money::format($range['min']).' et '.Money::format($range['max']) : Money::format($range['min']).' à '.Money::format($range['max']));
            @endphp
            <p class="small" style="margin:.375rem 0 0">Vos devis acceptés du même genre : {{ $range['usual'] ? 'le plus souvent ' : '' }}{{ $span }} HT par m²
                (médiane {{ Money::format($range['median']) }}, {{ $range['count'] }} devis).</p>
            @if ($perArea['position'] === 'low')
                <p class="alert alert-warning small" style="margin:.5rem 0 0">En dessous de vos prix habituels : vérifiez qu'il ne manque rien (dépose, zinguerie, échafaudage, déchets…).</p>
            @elseif ($perArea['position'] === 'high')
                <p class="alert alert-info small" style="margin:.5rem 0 0">Au-dessus de vos prix habituels : à justifier si le client compare (difficulté, matériaux, accès).</p>
            @endif
        @else
            <p class="small muted" style="margin:.375rem 0 0">La comparaison viendra avec vos devis acceptés faits depuis un métré ({{ $perArea['kind_label'] }}).</p>
        @endif
    </div>
@endif

@if ($address !== '')
    <details class="card fold" id="urbanisme" data-fold @if ($permit || $zones) open @endif>
        <summary class="card-head">
            <h2><x-icon name="house" class="card-title-icon" /> Urbanisme</h2>
            <span class="muted small">{{ $permit ? 'déclaration préalable' : ($zones ? 'secteur protégé' : 'secteur protégé ?') }} <x-icon name="chevron-down" class="fold-chevron" /></span>
        </summary>
        @if ($permit)
            <div class="alert alert-warning small">
                <strong>Déclaration préalable à prévoir</strong> : {{ implode(' ; ', $permit) }}.
                Changer l'aspect extérieur (matériau, couleur, fenêtre de toit) demande une déclaration préalable en mairie avant de commencer :
                1 mois d'instruction, 2 mois en secteur protégé (abords d'un monument historique, site patrimonial).
            </div>
        @endif
        @error('urbanism')<p class="alert alert-error small">{{ $message }}</p>@enderror
        @if ($sector && $sector['ok'])
            @if ($zones)
                <p class="small" style="margin-top:0"><strong>En secteur protégé</strong> (adresse reconnue : {{ $sector['label'] }}) :</p>
                <ul class="small">
                    @foreach ($zones as $zone)
                        <li>{{ $zone['label'] }}{{ $zone['name'] !== '' ? ' — '.$zone['name'] : '' }}</li>
                    @endforeach
                </ul>
                <p class="small muted">L'Architecte des Bâtiments de France donne son avis : matériaux et couleurs peuvent être imposés, délais allongés.</p>
            @else
                <p class="small" style="margin-top:0">Aucun secteur protégé trouvé (adresse reconnue : {{ $sector['label'] }}) dans les données publiques du Géoportail de l'urbanisme. Vérifiez que c'est bien l'adresse du chantier ; ces données peuvent être incomplètes : en cas de doute, demandez en mairie.</p>
            @endif
            <p class="small muted">Vérifié le {{ \Illuminate\Support\Carbon::parse($sector['checked_at'])->format('d/m/Y') }}.</p>
        @elseif ($sector && ! $errors->has('urbanism'))
            <p class="small">{{ $sector['error'] }}</p>
        @elseif (! $sector)
            <p class="small muted" style="margin-top:0">Le chantier est-il près d'un monument historique ou dans un site protégé ? L'adresse est située par le service public de l'IGN (comme la vue aérienne du métré).</p>
        @endif
        <div class="form-actions">
            <form method="POST" action="{{ route('quotes.urbanism', $quote) }}">
                @csrf
                <button class="btn btn-secondary btn-sm" type="submit"><x-icon name="map-trifold" /> {{ $sector ? 'Vérifier à nouveau' : 'Vérifier le secteur protégé' }}</button>
            </form>
            <a class="btn btn-secondary btn-sm" href="{{ UrbanismService::MAP }}" target="_blank" rel="noopener">Carte du Géoportail de l'urbanisme</a>
        </div>
    </details>
@endif
