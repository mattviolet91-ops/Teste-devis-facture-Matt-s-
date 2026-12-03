@php
    use App\Services\MeasurementCalculator as Calc;
    $accent = $colors['color_accent'] ?? '#3CBDE8';
    $primary = $colors['color_primary'] ?? '#494949';
    $ink = $colors['color_text'] ?? '#2C3E50';
    $address = $measurement->worksite?->fullAddress() ?: $measurement->client?->fullAddress();
@endphp
<html>
<head>
<style>
    body { font-family: figtree; font-size: 10pt; color: {{ $ink }}; line-height: 1.4; }
    .muted { color: #5F6F7D; }
    .small { font-size: 7.5pt; }
    table { border-collapse: collapse; }
    .doc-title { font-family: montserrat; font-weight: bold; font-size: 17pt; color: {{ $ink }}; }
    .doc-date { font-family: montserrat; font-size: 11pt; color: {{ $accent }}; font-weight: bold; }
    .rule { border-bottom: 2pt solid {{ $accent }}; height: 1pt; margin: 8pt 0 10pt; }
    .box { border: 0.6pt solid #D5DDE1; padding: 7pt 9pt; vertical-align: top; }
    .label { font-size: 7pt; text-transform: uppercase; letter-spacing: 0.5pt; color: #5F6F7D; font-weight: bold; }
    .items th { font-family: montserrat; font-size: 8pt; text-transform: uppercase; letter-spacing: 0.4pt; color: {{ $primary }}; text-align: left; border-bottom: 1pt solid {{ $accent }}; padding: 4pt 5pt; }
    .items td { border-bottom: 0.5pt solid #D5DDE1; padding: 6pt 5pt; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; }
    .check { width: 10pt; height: 10pt; border: 0.8pt solid #5F6F7D; }
</style>
</head>
<body>

<htmlpagefooter name="footer">
    <table width="100%" class="small muted" style="border-top: 0.5pt solid #D5DDE1;">
        <tr>
            <td style="padding-top: 3pt;">{{ $company['trade_name'] }} — {{ $company['address'] }}, {{ $company['postal_code'] }} {{ $company['city'] }} — {{ $company['phone'] }}</td>
            <td style="padding-top: 3pt; text-align: right; white-space: nowrap;" width="18%">page {PAGENO}/{nbpg}</td>
        </tr>
    </table>
</htmlpagefooter>
<sethtmlpagefooter name="footer" value="on" />

<table width="100%">
    <tr>
        <td width="55%" style="vertical-align: top;">
            <table><tr><td style="padding: 0 0 8pt 0;">
                @if ($logo)<img src="{{ $logo }}" style="height: 16mm;" />@else<span class="doc-title">{{ $company['trade_name'] }}</span>@endif
            </td></tr></table>
            <div class="small">
                <b>{{ $company['trade_name'] }}</b><br>
                {{ $company['address'] }}, {{ $company['postal_code'] }} {{ $company['city'] }}<br>
                {{ $company['phone'] }} · {{ $company['email'] }}
            </div>
        </td>
        <td width="45%" style="text-align: right; vertical-align: top;">
            <div class="doc-title">Liste de matériaux</div>
            <div class="doc-date">{{ now()->locale('fr')->isoFormat('D MMMM YYYY') }}</div>
        </td>
    </tr>
</table>
<div class="rule"></div>

<table width="100%">
    <tr>
        <td class="box" width="50%">
            <div class="label">Chantier</div>
            <b>{{ $measurement->title }}</b>
        </td>
        <td width="3%"></td>
        <td class="box" width="47%">
            <div class="label">Livraison</div>
            {{ $address ?: '—' }}
        </td>
    </tr>
</table>

<table width="100%" class="items" style="margin-top: 12pt;">
    <thead>
        <tr><th width="6%"></th><th>Matériau</th><th class="num" width="22%">Quantité nécessaire</th><th class="num" width="28%">À commander</th></tr>
    </thead>
    <tbody>
        @forelse ($materials as $m)
            <tr>
                <td><div class="check"></div></td>
                <td><b>{{ $m['name'] }}</b></td>
                <td class="num">{{ Calc::format($m['quantity']) }} {{ $m['unit'] }}</td>
                <td class="num"><b>@if ($m['sheets']){!! collect($m['sheets'])->map(fn ($s) => e($s['count'].' plaque'.($s['count'] > 1 ? 's' : '').' de '.Calc::format($s['length']).' m'))->implode('<br>') !!}@else{{ $m['packs'] !== null ? $m['packs'].' × '.$m['pack_label'] : Calc::format($m['quantity']).' '.$m['unit'] }}@endif</b></td>
            </tr>
        @empty
            <tr><td colspan="4" class="muted">Aucun matériau choisi dans le métré.</td></tr>
        @endforelse
    </tbody>
</table>
<p class="small muted" style="margin-top: 10pt;">Quantités calculées à partir du métré, marge de coupe et de perte comprise (sauf plaques coupées sur mesure et pièces comptées).</p>
</body>
</html>
