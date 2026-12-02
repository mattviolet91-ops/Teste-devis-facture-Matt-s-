{{-- Résultat d'un métré. Attend : $result (MeasurementCalculator::calculate), $catalog (prestations par id). Même rendu que measure.js. --}}
@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\MaterialLibrary;
    $surfaceTotals = array_filter($result['by_surface']);
    $lengthTotals = array_filter($result['by_length']);
    $services = collect($result['services'])->map(fn ($s) => $s + ['item' => $catalog[$s['catalog_item_id']] ?? null])->filter(fn ($s) => $s['item']);
@endphp
@foreach ($result['problems'] as $problem)
    <p class="alert alert-error small" role="alert">{{ $problem }}</p>
@endforeach

@if ($surfaceTotals || $lengthTotals)
    <ul class="stat-list measure-totals">
        @foreach ($surfaceTotals as $type => $total)
            <li><span>{{ MaterialLibrary::SURFACE_TOTALS[$type] }}</span><strong>{{ Calc::format($total) }} m²</strong></li>
        @endforeach
        @foreach ($lengthTotals as $type => $total)
            <li><span>{{ MaterialLibrary::LENGTH_TYPES[$type] }}</span><strong>{{ Calc::format($total) }} ml</strong></li>
        @endforeach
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

@if ($services->isNotEmpty())
    <h3 class="measure-subtitle">Prestations</h3>
    <ul class="stat-list measure-materials">
        @foreach ($services as $s)
            <li>
                <span>{{ $s['item']->name }}<br><span class="muted small">{{ $s['basis_label'] }} : {{ Calc::format($s['quantity']) }} {{ $s['item']->unit }} × {{ \App\Support\Money::format($s['item']->unit_price) }}</span></span>
                <strong>{{ \App\Support\Money::format((int) round($s['quantity'] * $s['item']->unit_price)) }} HT</strong>
            </li>
        @endforeach
        <li><span>Total des prestations</span><strong>{{ \App\Support\Money::format((int) $services->sum(fn ($s) => (int) round($s['quantity'] * $s['item']->unit_price))) }} HT</strong></li>
    </ul>
@endif

@if ($result['materials'])
    <h3 class="measure-subtitle">Matériaux{{ $result['margin'] > 0 ? ' (marge de '.Calc::format($result['margin']).' % comprise)' : '' }}</h3>
    <ul class="stat-list measure-materials">
        @foreach ($result['materials'] as $m)
            <li>
                <span>{{ $m['name'] }}<br><span class="muted small">{{ $m['detail'] }}</span></span>
                <strong>
                    {{ Calc::format($m['quantity']) }} {{ $m['unit'] }}
                    @if ($m['packs'] !== null)<br><span class="small">soit {{ $m['packs'] }} × {{ $m['pack_label'] }}</span>@endif
                </strong>
            </li>
        @endforeach
    </ul>
@endif
