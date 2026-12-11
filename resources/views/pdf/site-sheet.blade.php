@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Services\SiteSheet;
    use App\Services\WeatherService;
    $accent = $colors['color_accent'] ?? '#3CBDE8';
    $primary = $colors['color_primary'] ?? '#494949';
    $ink = $colors['color_text'] ?? '#2C3E50';
    $client = $intervention->client;
@endphp
<html>
<head>
<style>
    body { font-family: figtree; font-size: 10pt; color: {{ $ink }}; line-height: 1.4; }
    .muted { color: #5F6F7D; }
    .small { font-size: 8pt; }
    table { border-collapse: collapse; }
    .doc-title { font-family: montserrat; font-weight: bold; font-size: 17pt; color: {{ $ink }}; }
    .doc-date { font-family: montserrat; font-size: 11pt; color: {{ $accent }}; font-weight: bold; }
    .rule { border-bottom: 2pt solid {{ $accent }}; height: 1pt; margin: 8pt 0 10pt; }
    h2 { font-family: montserrat; font-size: 10pt; text-transform: uppercase; letter-spacing: 0.5pt; color: {{ $primary }}; border-bottom: 1pt solid {{ $accent }}; padding-bottom: 2pt; margin: 12pt 0 5pt; }
    .items td { border-bottom: 0.5pt solid #D5DDE1; padding: 4pt 5pt; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; }
    .warn { background: #FFF4E5; color: #8A4B00; padding: 5pt 7pt; margin: 4pt 0; }
    .check { width: 9pt; height: 9pt; border: 0.8pt solid #5F6F7D; }
    ul { margin: 2pt 0 0 0; padding-left: 14pt; }
    li { margin: 1pt 0; }
</style>
</head>
<body>

<htmlpagefooter name="footer">
    <table width="100%" class="small muted" style="border-top: 0.5pt solid #D5DDE1;">
        <tr>
            <td style="padding-top: 3pt;">{{ $company['trade_name'] }} — fiche chantier, sans prix</td>
            <td style="padding-top: 3pt; text-align: right; white-space: nowrap;" width="18%">page {PAGENO}/{nbpg}</td>
        </tr>
    </table>
</htmlpagefooter>
<sethtmlpagefooter name="footer" value="on" />

<table width="100%">
    <tr>
        <td width="50%" style="vertical-align: top;">
            @if ($logo)<img src="{{ $logo }}" style="height: 14mm;" />@else<span class="doc-title">{{ $company['trade_name'] }}</span>@endif
        </td>
        <td width="50%" style="text-align: right; vertical-align: top;">
            <div class="doc-title">Fiche chantier</div>
            <div class="doc-date">{{ ucfirst($intervention->whenLabel()) }}</div>
        </td>
    </tr>
</table>
<div class="rule"></div>

<p style="margin: 0 0 4pt;"><b>{{ $intervention->title }}</b>@if ($intervention->people()->isNotEmpty()) <span class="muted">· {{ $intervention->peopleLabel() }}</span>@endif</p>

@foreach ($warnings as $warning)
    <div class="warn small">{{ $warning }}</div>
@endforeach

<h2>Où et avec qui</h2>
<table width="100%" class="items">
    @if ($address)<tr><td width="30%" class="muted">Adresse</td><td>{{ $address }}</td></tr>@endif
    @if ($intervention->worksite?->contact_name)<tr><td class="muted">Contact sur place</td><td>{{ $intervention->worksite->contact_name }} {{ $intervention->worksite->contact_phone }}</td></tr>@endif
    @if ($client)<tr><td class="muted">Client</td><td>{{ $client->displayName() }} {{ $client->phone }}</td></tr>@endif
    @foreach ($access as $line)<tr><td colspan="2">{{ $line }}</td></tr>@endforeach
</table>

@if ($work || $measures)
    <h2>À faire</h2>
    <table width="100%" class="items">
        @foreach ($work as $line)<tr><td>{{ $line['title'] }}</td><td class="num">{{ $line['quantity'] }}</td></tr>@endforeach
        @foreach ($measures as [$label, $value])<tr><td class="muted">{{ $label }}</td><td class="num">{{ $value }}</td></tr>@endforeach
    </table>
    @if ($difficulty)<p class="small muted">Chantier difficile : {{ implode(', ', $difficulty) }}.</p>@endif
@endif

@if ($materials || ($scaffold['area'] ?? 0) > 0 || $removal)
    <h2>Matériel à charger</h2>
    <table width="100%" class="items">
        @foreach ($materials as [$name, $quantity])<tr><td width="12pt"><div class="check"></div></td><td>{{ $name }}</td><td class="num">{{ $quantity }}</td></tr>@endforeach
        @if (($scaffold['area'] ?? 0) > 0)<tr><td><div class="check"></div></td><td>Échafaudage</td><td class="num">{{ Calc::format($scaffold['area']) }} m² · {{ Calc::format($scaffold['length']) }} ml de façade</td></tr>@endif
        @if ($removal)<tr><td><div class="check"></div></td><td>Dépose : {{ mb_strtolower($removal['label']) }}</td><td class="num">≈ {{ Calc::format($removal['weight'] / 1000, 1) }} t · {{ $removal['big_bags'] }} big bag{{ $removal['big_bags'] > 1 ? 's' : '' }} ou {{ $removal['skips'] }} benne{{ $removal['skips'] > 1 ? 's' : '' }}</td></tr>@endif
    </table>
    @if ($permit)<p class="small">Autorisation de voirie : {{ \App\Services\RoadPermits::STATES[$permit['state']] ?? 'à demander' }} ({{ implode(', ', $permit['reasons']) }}).</p>@endif
@endif

<h2>Sécurité</h2>
<ul class="small">
    @foreach ($safety as $line)<li>{{ $line }}</li>@endforeach
</ul>

@if ($weather)
    <h2>Météo</h2>
    <table width="100%" class="items small">
        @foreach ($weather as $date => $meteo)
            <tr><td width="30%">{{ ucfirst(\Illuminate\Support\Carbon::parse($date)->locale('fr')->isoFormat('dddd D MMMM')) }}</td><td>{{ WeatherService::summary($meteo) }}{{ $meteo['alerts'] ? ' — '.implode(', ', $meteo['alerts']) : '' }}</td></tr>
        @endforeach
    </table>
@endif

@if ($intervention->notes)
    <h2>Notes</h2>
    <p class="small">{!! nl2br(e($intervention->notes)) !!}</p>
@endif

@php $images = $photos->map(fn ($photo) => SiteSheet::photoPath($photo))->filter()->values(); @endphp
@if ($images->isNotEmpty())
    <h2>Photos du métré</h2>
    <table width="100%">
        @foreach ($images->chunk(2) as $pair)
            <tr>
                @foreach ($pair as $path)<td width="50%" style="padding: 3pt;"><img src="{{ $path }}" style="width: 85mm;" /></td>@endforeach
            </tr>
        @endforeach
    </table>
@endif

</body>
</html>
