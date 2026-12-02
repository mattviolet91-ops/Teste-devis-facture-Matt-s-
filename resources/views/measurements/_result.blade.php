{{-- Résultat d'un métré. Attend : $result (MeasurementCalculator::calculate). --}}
@php
    $n = fn (float $v, int $d = 2) => rtrim(rtrim(number_format($v, $d, ',', "\u{202F}"), '0'), ',') ?: '0';
    $surfaceTotals = array_filter($result['by_surface']);
    $lengthTotals = array_filter($result['by_length']);
@endphp
@foreach ($result['problems'] as $problem)
    <p class="alert alert-error small" role="alert">{{ $problem }}</p>
@endforeach

@if ($surfaceTotals || $lengthTotals)
    <ul class="stat-list measure-totals">
        @foreach ($surfaceTotals as $type => $total)
            <li><span>{{ ['roof' => 'Toiture', 'gable' => 'Pignons', 'wall' => 'Murs et façades', 'wood' => 'Boiseries', 'other' => 'Autres surfaces'][$type] }}</span><strong>{{ $n($total) }} m²</strong></li>
        @endforeach
        @foreach ($lengthTotals as $type => $total)
            <li><span>{{ \App\Support\MaterialLibrary::LENGTH_TYPES[$type] }}</span><strong>{{ $n($total) }} ml</strong></li>
        @endforeach
    </ul>
@else
    <p class="muted small">Saisissez des mesures : les surfaces et les quantités s'affichent ici.</p>
@endif

@if (count($result['surfaces']) > 0 && collect($result['surfaces'])->sum('gross') > 0)
    <details class="measure-detail">
        <summary>Détail des surfaces</summary>
        <ul class="stat-list">
            @foreach ($result['surfaces'] as $s)
                <li>
                    <span>{{ $s['number'] }}. {{ $s['label'] ?: $s['type_label'] }}@if ($s['count'] > 1) × {{ $s['count'] }}@endif
                        @if ($s['factor'] > 1)<span class="muted small"> · pente × {{ $n($s['factor'], 3) }}</span>@endif
                        @if ($s['openings'] > 0)<span class="muted small"> · − {{ $n($s['openings']) }} m² d'ouvertures</span>@endif
                    </span>
                    <strong>{{ $n($s['area']) }} m²</strong>
                </li>
            @endforeach
        </ul>
    </details>
@endif

@if ($result['materials'])
    <h3 class="measure-subtitle">Matériaux{{ $result['margin'] > 0 ? ' (marge de '.$n($result['margin']).' % comprise)' : '' }}</h3>
    <ul class="stat-list measure-materials">
        @foreach ($result['materials'] as $m)
            <li>
                <span>{{ $m['name'] }}<br><span class="muted small">{{ $m['detail'] }}</span></span>
                <strong>
                    {{ $n($m['quantity']) }} {{ $m['unit'] }}
                    @if ($m['packs'] !== null)<br><span class="small">soit {{ $m['packs'] }} × {{ $m['pack_label'] }}</span>@endif
                </strong>
            </li>
        @endforeach
    </ul>
@endif
