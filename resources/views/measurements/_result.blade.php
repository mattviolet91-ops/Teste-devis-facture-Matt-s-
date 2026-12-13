{{-- Résultat d'un métré. Attend : $result (MeasurementCalculator::calculate), $catalog (prestations par id) ;
     facultatif : $showCosts (prix d'achat et marge, administrateurs). Même rendu que measure.js. --}}
@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\MaterialLibrary;
    use App\Support\MeasurementQuote;
    use App\Support\Money;
    $showCosts = $showCosts ?? (bool) auth()->user()?->isAdmin();
    // Franchise de TVA : prix TTC ; entreprise assujettie : HT.
    $tax = MaterialLibrary::priceTax();
    $surfaceTotals = array_filter($result['by_surface']);
    $lengthTotals = array_filter($result['by_length']);
    $countTotals = array_filter($result['counts'] ?? []);
    $scaffold = $result['scaffold'] ?? ['area' => 0, 'length' => 0];
    $services = collect($result['services'])->map(fn ($s) => $s + ['item' => $catalog[$s['catalog_item_id']] ?? null])->filter(fn ($s) => $s['item']);
    $amount = fn ($s) => (int) round($s['quantity'] * $s['item']->unit_price);
    $time = ($result['time'] ?? []) + ['hours' => 0, 'extra' => 0, 'extra_labels' => [], 'base_hours' => 0];
    $downpipe = $result['downpipe'] ?? null;
    // Chantier difficile : plus-value sur la main d'œuvre (hors options), au même pourcentage que le temps.
    $servicesFirm = (int) $services->reject(fn ($s) => $s['option'])->sum($amount);
    $plusValue = $time['extra'] > 0 && $servicesFirm > 0 ? (int) round($servicesFirm * $time['extra'] / 100) : 0;
    $removal = $result['removal'] ?? null;
    // Prix de vente des fournitures reliées à la bibliothèque (hors options), pour la marge.
    $materials = collect($result['materials'])->map(fn ($m) => $m + ['selling' => MeasurementQuote::selling($m, ($m['catalog_item_id'] ?? null) ? ($catalog[$m['catalog_item_id']] ?? null) : null)]);
    $firm = $materials->reject(fn ($m) => $m['option']);
    $buy = (int) $firm->sum(fn ($m) => (int) ($m['cost'] ?? 0));
    $sell = (int) $firm->sum(fn ($m) => (int) ($m['selling'] ?? 0));
    $pairs = $firm->filter(fn ($m) => $m['cost'] !== null && $m['selling'] !== null);
    $gain = (int) $pairs->sum(fn ($m) => $m['selling'] - $m['cost']);
    $gainBase = (int) $pairs->sum('selling');
@endphp
@foreach ($result['problems'] as $problem)
    <p class="alert alert-error small" role="alert">{{ $problem }}</p>
@endforeach
@foreach ($result['warnings'] ?? [] as $warning)
    <p class="alert alert-warning small measure-warning">{{ $warning }}</p>
@endforeach

@if ($surfaceTotals || $lengthTotals)
    <ul class="stat-list measure-totals">
        @foreach ($surfaceTotals as $type => $total)
            <li><span>{{ MaterialLibrary::SURFACE_TOTALS[$type] }}</span><strong>{{ Calc::format($total) }} m²</strong></li>
        @endforeach
        @foreach ($lengthTotals as $type => $total)
            <li><span>{{ MaterialLibrary::LENGTH_TYPES[$type] }}</span><strong>{{ Calc::format($total) }} ml</strong></li>
        @endforeach
        @foreach ($countTotals as $type => $total)
            <li><span>{{ MaterialLibrary::COUNT_TYPES[$type] }}</span><strong>{{ $total }}</strong></li>
        @endforeach
        @if ($scaffold['area'] > 0)
            <li><span>Échafaudage<br><span class="muted small">{{ Calc::format($scaffold['length']) }} ml de façade</span></span><strong>{{ Calc::format($scaffold['area']) }} m²</strong></li>
        @endif
        @if ($downpipe)
            <li><span>Diamètre des descentes conseillé<br><span class="muted small">{{ Calc::format($downpipe['per']) }} m² de toit en plan par descente (1 cm² de section par m²)</span></span><strong>{{ $downpipe['diameter'] ? 'Ø '.$downpipe['diameter'].' mm' : 'ajoutez une descente' }}</strong></li>
        @endif
    </ul>
@else
    <p class="muted small">Saisissez des mesures : les surfaces et les quantités s'affichent ici.</p>
@endif

@if (collect($result['surfaces'])->sum('gross') > 0)
    <details class="measure-detail">
        <summary>Détail des surfaces</summary>
        <ul class="stat-list">
            @foreach ($result['surfaces'] as $s)
                <li>
                    <span>{{ $s['number'] }}. {{ $s['label'] ?: $s['type_label'] }}@if ($s['count'] > 1) × {{ $s['count'] }}@endif
                        @if ($s['rampant'] !== null)<span class="muted small"> · rampant {{ Calc::format($s['rampant']) }} m · pente {{ Calc::format($s['slope_deg'], 1) }}° ({{ Calc::format($s['slope_pct'], 0) }} %)</span>@endif
                        @if ($s['openings'] > 0)<span class="muted small"> · − {{ Calc::format($s['openings']) }} m² d'ouvertures</span>@endif
                    </span>
                    <strong>{{ Calc::format($s['area']) }} m²</strong>
                </li>
            @endforeach
        </ul>
    </details>
@endif

@if ($removal)
    <h3 class="measure-subtitle">Dépose et déchets</h3>
    <ul class="stat-list">
        <li>
            <span>{{ $removal['label'] }}<br><span class="muted small">{{ Calc::format($removal['area']) }} m² × {{ Calc::format($removal['kg_per_m2']) }} kg/m² · ≈ {{ Calc::format($removal['volume'], 1) }} m³</span></span>
            <strong>≈ {{ Calc::format($removal['weight'] / 1000, 1) }} t<br><span class="small">{{ $removal['big_bags'] }} big bag{{ $removal['big_bags'] > 1 ? 's' : '' }} ou {{ $removal['skips'] }} benne{{ $removal['skips'] > 1 ? 's' : '' }} de 8 m³</span></strong>
        </li>
    </ul>
@endif

@if ($services->isNotEmpty())
    <h3 class="measure-subtitle">Prestations</h3>
    <ul class="stat-list measure-materials">
        @foreach ($services as $s)
            <li>
                <span>{{ $s['item']->name }}@if ($s['option']) <span class="badge badge-info">option</span>@endif<br><span class="muted small">{{ $s['basis_label'] }} : {{ Calc::format($s['quantity']) }} {{ $s['item']->unit }} × {{ Money::format($s['item']->unit_price) }}@if ($s['hours'] > 0) · {{ Calc::format($s['hours']) }} h @endif</span></span>
                <strong>{{ Money::format($amount($s)) }} {{ $tax }}</strong>
            </li>
        @endforeach
        @if ($plusValue > 0)
            <li><span>Plus-value pour difficulté (+{{ Calc::format($time['extra'], 1) }} %)<br><span class="muted small">{{ implode(', ', $time['extra_labels']) }}</span></span><strong>{{ Money::format($plusValue) }} {{ $tax }}</strong></li>
        @endif
        <li><span>Total des prestations{{ $services->contains('option', true) ? ' (hors options)' : '' }}</span><strong>{{ Money::format($servicesFirm + $plusValue) }} {{ $tax }}</strong></li>
    </ul>
@endif

@if ($time['hours'] > 0)
    <h3 class="measure-subtitle">Temps de travail</h3>
    <ul class="stat-list">
        <li><span>Heures estimées (hors options)@if ($time['extra'] > 0)<br><span class="muted small">{{ Calc::format($time['base_hours']) }} h + {{ Calc::format($time['extra'], 1) }} % ({{ implode(', ', $time['extra_labels']) }})</span>@endif</span><strong>{{ Calc::format($time['hours']) }} h</strong></li>
        <li><span>Durée pour {{ $time['team'] }} personne{{ $time['team'] > 1 ? 's' : '' }} ({{ Calc::format($time['day_hours']) }} h par jour)</span><strong>environ {{ Calc::format($time['days'], 1) }} jour{{ $time['days'] > 1 ? 's' : '' }}</strong></li>
    </ul>
@endif

@if ($result['materials'])
    <h3 class="measure-subtitle">Matériaux{{ $result['margin'] > 0 ? ' (marge de '.Calc::format($result['margin']).' % comprise)' : '' }}</h3>
    <ul class="stat-list measure-materials">
        @foreach ($materials as $m)
            <li>
                @php $packs = MeasurementQuote::packText($m); @endphp
                <span>{{ $m['name'] }}@if ($m['option']) <span class="badge badge-info">option</span>@elseif (! empty($m['manual']) && empty($m['free'])) <span class="badge">saisie</span>@endif<br><span class="muted small">{{ $m['detail'] }}</span></span>
                <strong>
                    {{ Calc::format($m['quantity']) }} {{ $m['unit'] }}
                    @if ($packs !== null)<br><span class="small">soit {{ $packs }}</span>@endif
                    @if ($showCosts && $m['cost'] !== null)<br><span class="small muted">achat {{ Money::format($m['cost']) }} {{ $tax }}</span>@endif
                    @if (! empty($m['free']) && $m['selling'] !== null)<br><span class="small muted">vente {{ Money::format($m['selling']) }} {{ $tax }}</span>@endif
                </strong>
            </li>
        @endforeach
    </ul>
@endif
@foreach ($result['notes'] ?? [] as $note)
    <p class="alert alert-info small measure-note">{{ $note }}</p>
@endforeach

@if ($showCosts && ($buy > 0 || $sell > 0))
    <h3 class="measure-subtitle">Achat et marge des fournitures <span class="badge">vous seul</span></h3>
    <ul class="stat-list">
        @if ($buy > 0)<li><span>Achat des matériaux (hors options)</span><strong>{{ Money::format($buy) }} {{ $tax }}</strong></li>@endif
        @if ($sell > 0)<li><span>Vente des fournitures (prix de la bibliothèque)</span><strong>{{ Money::format($sell) }} {{ $tax }}</strong></li>@endif
        @if ($pairs->isNotEmpty())
            <li><span>Marge sur les fournitures<br><span class="muted small">matériaux ayant un prix d'achat et un prix de vente</span></span><strong>{{ Money::format($gain) }} {{ $tax }}{{ $gainBase > 0 ? ' ('.Calc::format($gain / $gainBase * 100, 0).' %)' : '' }}</strong></li>
        @endif
    </ul>
@endif
