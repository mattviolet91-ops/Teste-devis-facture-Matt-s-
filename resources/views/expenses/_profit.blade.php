{{-- Rentabilité d'un chantier : prévu (métré) et réel (frais + heures). Attend : $job, $profit (JobCostService::profitability). --}}
@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\Money;
    $ht = $job['franchise'] ? '' : ' HT';
    $plan = $profit['planned'];
    $real = $profit['real'];
    $sale = $profit['sale'];
    $percent = fn (int $margin) => $sale > 0 ? ' ('.Calc::format($margin / $sale * 100, 0).' %)' : '';
    // Coût retiré du montant : « − 120,00 € », « 0,00 € » sans signe, « — » si inconnu.
    $minus = fn (?int $v) => $v === null ? '—' : ($v > 0 ? '− '.Money::format($v) : Money::format(0));
@endphp
<div class="card" id="rentabilite">
    <div class="card-head">
        <h2><x-icon name="chart" class="card-title-icon" /> Rentabilité{{ $ht }}</h2>
        <span class="badge">Visible par vous seul</span>
    </div>
    <table class="actuals-table">
        <thead><tr><th scope="col"></th>@if ($plan)<th scope="col" class="num">Prévu</th>@endif<th scope="col" class="num">Réel</th></tr></thead>
        <tbody>
            <tr><th scope="row">Montant du chantier</th>@if ($plan)<td class="num">{{ Money::format($sale) }}</td>@endif<td class="num">{{ Money::format($sale) }}</td></tr>
            <tr><th scope="row">Matériaux et frais</th>@if ($plan)<td class="num">{{ $minus($plan['materials']) }}</td>@endif<td class="num">{{ $minus($real['costs']) }}</td></tr>
            <tr><th scope="row">Heures</th>@if ($plan)<td class="num">{{ Calc::format($plan['hours']) }} h</td>@endif<td class="num">{{ Calc::format($real['hours']) }} h</td></tr>
            <tr><th scope="row">Main d'œuvre</th>@if ($plan)<td class="num">{{ $minus($plan['labor']) }}</td>@endif<td class="num">{{ $minus($real['labor']) }}</td></tr>
            <tr class="total-row">
                <th scope="row">Marge</th>
                @if ($plan)<td class="num"><strong>{{ Money::format($plan['margin']) }}</strong><br><span class="small muted">{{ trim($percent($plan['margin']), ' ()') }}</span></td>@endif
                <td class="num"><strong class="{{ $real['margin'] < 0 ? 'text-danger' : '' }}">{{ Money::format($real['margin']) }}</strong><br><span class="small muted">{{ trim($percent($real['margin']), ' ()') }}</span></td>
            </tr>
        </tbody>
    </table>
    @if ($profit['gap'] !== null && ($real['hours'] > 0 || $real['costs'] > 0))
        <p class="small {{ $profit['gap'] < 0 ? 'text-danger' : '' }}" style="margin:.75rem 0 0"><strong>{{ $profit['gap'] < 0 ? 'Marge réelle inférieure au prévu de '.Money::format(-$profit['gap']) : 'Marge réelle supérieure au prévu de '.Money::format($profit['gap']) }}.</strong>
            @if ($plan['hours'] > 0 && $real['hours'] > 0) Heures : {{ $real['hours'] > $plan['hours'] ? '+' : '' }}{{ Calc::format($real['hours'] - $plan['hours']) }} h par rapport au métré.@endif
        </p>
    @endif
    <ul class="small muted rentabilite-notes">
        @if (! $plan)
            <li>Pas de prévu : aucun devis de ce chantier n'a été préparé depuis un métré.</li>
        @else
            <li>Prévu d'après le métré : @foreach ($profit['measurements'] as $m)<a href="{{ route('measurements.show', $m) }}">{{ $m->title }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</li>
            @if ($plan['materials'] === null)<li>Prix d'achat des matériaux non renseignés : <a href="{{ route('settings.materials') }}">Réglages → Matériaux</a>.</li>@endif
            @if ($plan['hours'] > 0 && $profit['rate'] === null)<li>Coûts horaires non renseignés : <a href="{{ route('settings.labor') }}">Réglages → Main d'œuvre</a>.</li>@endif
            @if ($plan['hours'] <= 0)<li>Pas d'heures prévues : indiquez le temps par unité des prestations dans le métré.</li>@endif
            @if ($profit['rate'] !== null && $plan['hours'] > 0)<li>Main d'œuvre prévue au coût moyen de l'équipe : {{ Money::format($profit['rate']) }} / h.</li>@endif
        @endif
        @if ($profit['missing_rates'] > 0)<li>{{ $profit['missing_rates'] }} ligne(s) d'heures sans coût horaire, non chiffrée(s).</li>@endif
        <li>Le montant du chantier est celui des devis acceptés (ou de ce qui est déjà facturé s'il est plus élevé).</li>
    </ul>
</div>
