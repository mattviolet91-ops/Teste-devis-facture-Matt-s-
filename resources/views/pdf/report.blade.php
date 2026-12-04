@php
    $accent = $colors['color_accent'] ?? '#3CBDE8';
    $primary = $colors['color_primary'] ?? '#494949';
    $ink = $colors['color_text'] ?? '#2C3E50';
    $client = $report->client;
    $paragraphs = fn (?string $text) => collect(preg_split('/\R{2,}/', trim((string) $text)))->filter(fn ($p) => trim($p) !== '');
    $photoGroups = \App\Models\Photo::pairBeforeAfter($report->photos);
    $img = fn ($photo) => \Illuminate\Support\Facades\Storage::disk('local')->path($photo->displayPath());
    $kind = $report->kind();
    $date = fn ($value) => \Illuminate\Support\Carbon::parse($value)->format('d/m/Y');
    $stamp ??= null;
    $clientSignature ??= null;
    $refQuote ??= null;
    $refInvoice ??= null;
    // Couleurs des états (rapport de vérification).
    $stateColors = ['ok' => '#2E7D32', 'watch' => '#A15C00', 'repair' => '#C4500E', 'urgent' => '#C62828', 'na' => '#5F6F7D'];
    $overallColors = ['good' => '#2E7D32', 'watch' => '#A15C00', 'works' => '#C4500E', 'urgent' => '#C62828'];
@endphp
<html>
<head>
<style>
    body { font-family: figtree; font-size: 9.5pt; color: {{ $ink }}; line-height: 1.4; }
    .muted { color: #5F6F7D; }
    .small { font-size: 7.5pt; }
    table { border-collapse: collapse; }
    .doc-title { font-family: montserrat; font-weight: bold; font-size: 17pt; color: {{ $ink }}; }
    .doc-date { font-family: montserrat; font-size: 11pt; color: {{ $accent }}; font-weight: bold; }
    .rule { border-bottom: 2pt solid {{ $accent }}; height: 1pt; margin: 8pt 0 10pt; }
    .box { border: 0.6pt solid #D5DDE1; padding: 7pt 9pt; vertical-align: top; }
    .label { font-size: 7pt; text-transform: uppercase; letter-spacing: 0.5pt; color: #5F6F7D; font-weight: bold; }
    .subject { font-family: montserrat; font-weight: bold; font-size: 12pt; margin: 12pt 0 4pt; }
    .section { font-family: montserrat; font-weight: bold; font-size: 10pt; text-transform: uppercase; letter-spacing: 0.5pt; color: {{ $primary }};
        border-bottom: 1pt solid {{ $accent }}; padding-bottom: 2pt; margin: 12pt 0 5pt; }
    .text p { margin: 0 0 5pt; }
    .insurance { background: #F3F9FC; border-left: 3pt solid {{ $accent }}; padding: 6pt 9pt; font-size: 7.8pt; color: #3E4F5E; margin-top: 12pt; }
    .photo { vertical-align: top; padding: 0 4pt 10pt; page-break-inside: avoid; }
    .checks th { background: #F3F9FC; text-align: left; font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.4pt; color: #5F6F7D; padding: 4pt 6pt; border-bottom: 0.8pt solid #D5DDE1; }
    .checks td { padding: 4pt 6pt; border-bottom: 0.5pt solid #E3E9EC; vertical-align: top; font-size: 8.8pt; }
    .overall { color: #fff; padding: 6pt 9pt; font-family: montserrat; font-weight: bold; font-size: 10pt; }
    .tick { border: 0.7pt solid #2C3E50; width: 10pt; height: 10pt; text-align: center; font-weight: bold; font-size: 8pt; }
    .formal { font-size: 10pt; line-height: 1.5; }
</style>
</head>
<body>

<htmlpagefooter name="footer">
    <table width="100%" class="small muted" style="border-top: 0.5pt solid #D5DDE1;">
        <tr>
            <td style="padding-top: 3pt;">{{ $company['trade_name'] }} ({{ $company['legal_form'] }}) — {{ $company['address'] }}, {{ $company['postal_code'] }} {{ $company['city'] }} — SIRET {{ $company['siret'] }}</td>
            <td style="padding-top: 3pt; text-align: right; white-space: nowrap;" width="18%">page {PAGENO}/{nbpg}</td>
        </tr>
    </table>
</htmlpagefooter>
<sethtmlpagefooter name="footer" value="on" />

<table width="100%">
    <tr>
        <td width="55%" style="vertical-align: top;">
            <table><tr><td style="padding: 0 0 8pt 0;">
                @if ($logo)<img src="{{ $logo }}" style="height: 18mm;" />@else<span class="doc-title">{{ $company['trade_name'] }}</span>@endif
            </td></tr></table>
            <div class="small">
                <b>{{ $company['trade_name'] }}</b> ({{ $company['legal_form'] }})<br>
                {{ $company['address'] }}, {{ $company['postal_code'] }} {{ $company['city'] }}<br>
                {{ $company['phone'] }} · {{ $company['email'] }}<br>
                SIRET {{ $company['siret'] }}
                @if (! empty($company['agreements']))<br>{{ $company['agreements'] }}@endif
            </div>
        </td>
        <td width="45%" style="text-align: right; vertical-align: top;">
            <div class="doc-title">{{ $report->documentTitle() }}</div>
            @if ($report->number)<div class="doc-date">N° {{ $report->number }}</div>@endif
            <div class="{{ $report->number ? 'small muted' : 'doc-date' }}">{{ $kind === 'certificate' ? 'Fait le '.$date($report->detail('issued_on', $report->created_at ?? now())) : $report->visit_date->locale('fr')->isoFormat('D MMMM YYYY') }}</div>
        </td>
    </tr>
</table>
<div class="rule"></div>

<table width="100%">
    <tr>
        <td class="box" width="50%">
            <div class="label">Client</div>
            @if ($client)
                <b>{{ $client->displayName() }}</b><br>
                @if ($client->fullAddress()){{ $client->fullAddress() }}<br>@endif
                {{ collect([$client->phone, $client->email])->filter()->implode(' · ') }}
            @endif
        </td>
        <td width="3%"></td>
        <td class="box" width="47%">
            <div class="label">Lieu de l'intervention</div>
            @if ($report->worksite)
                @if ($report->worksite->label)<b>{{ $report->worksite->label }}</b><br>@endif
                {{ $report->worksite->fullAddress() }}
            @else
                {{ $client?->fullAddress() }}
            @endif
        </td>
    </tr>
</table>

<div class="subject">{{ $report->title }}</div>

@if ($kind === 'verification')
    @php $overall = $report->overall(); $items = $report->checkedItems(); @endphp
    <table width="100%" style="margin: 4pt 0 2pt;"><tr><td class="overall" style="background: {{ $overallColors[$overall] }};">État général : {{ \App\Models\Report::OVERALL[$overall] }}</td></tr></table>
    @if ($items)
        <div class="section">Points contrôlés</div>
        <table width="100%" class="checks">
            <tr><th width="34%">Point</th><th width="17%">État</th><th>Observations</th></tr>
            @foreach ($items as $item)
                <tr>
                    <td><b>{{ $item['label'] }}</b></td>
                    <td style="color: {{ $stateColors[$item['state']] }}; font-weight: bold;">{{ \App\Models\Report::STATES[$item['state']] }}</td>
                    <td>{{ $item['comment'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif
    @if (trim((string) $report->findings) !== '')
        <div class="section">Conclusion</div>
        <div class="text">@foreach ($paragraphs($report->findings) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @endif
@elseif ($kind === 'certificate')
    <div class="formal">
        <p><b>{{ $company['trade_name'] }}</b> ({{ $company['legal_form'] }}), SIRET {{ $company['siret'] }}, dont le siège est situé {{ $company['address'] }}, {{ $company['postal_code'] }} {{ $company['city'] }},
            certifie avoir réalisé, pour le compte de <b>{{ $client?->displayName() }}</b>{{ $report->address() ? ', à l\'adresse '.$report->address() : '' }}, {{ $report->detail('maintenance') && $report->detail('works') ? 'l\'entretien et les travaux décrits ci-dessous' : ($report->detail('works') ? 'les travaux décrits ci-dessous' : 'l\'entretien décrit ci-dessous') }}.</p>
    </div>
    @if ($report->detail('maintenance'))
        <div class="section">Entretien réalisé le {{ $report->visit_date->format('d/m/Y') }}</div>
        <ul>
            @foreach ($report->detail('operations', []) as $operation)<li>{{ $operation }}</li>@endforeach
            @foreach (\App\Services\ReportService::lines((string) $report->detail('operations_other')) as $operation)<li>{{ $operation }}</li>@endforeach
        </ul>
        @if ($report->detail('next_maintenance'))
            <p>Prochain entretien conseillé : <b>{{ $report->visit_date->copy()->addMonths((int) $report->detail('next_maintenance'))->locale('fr')->isoFormat('MMMM YYYY') }}</b>.</p>
        @endif
    @endif
    @if ($report->detail('works'))
        <div class="section">Travaux réalisés{{ $report->detail('works_start') ? ' du '.$date($report->detail('works_start')).' au '.$report->visit_date->format('d/m/Y') : ', terminés le '.$report->visit_date->format('d/m/Y') }}</div>
        <div class="text">@foreach ($paragraphs($report->work_done) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @endif
    @if ($refQuote || $refInvoice)
        <p class="small">{{ collect([$refQuote ? 'Devis n° '.$refQuote->number : null, $refInvoice ? 'Facture n° '.$refInvoice->number : null])->filter()->implode(' · ') }}</p>
    @endif
    @if (trim((string) $report->findings) !== '')
        <div class="section">Observations</div>
        <div class="text">@foreach ($paragraphs($report->findings) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @endif
@elseif ($kind === 'reception')
    @php $reserves = (bool) $report->detail('reserves'); @endphp
    <div class="section">Travaux réceptionnés</div>
    <div class="text">@foreach ($paragraphs($report->work_done) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @if ($refQuote || $report->detail('works_end'))
        <p class="small">{{ collect([$refQuote ? 'Devis n° '.$refQuote->number : null, $report->detail('works_end') ? 'Travaux terminés le '.$date($report->detail('works_end')) : null])->filter()->implode(' · ') }}</p>
    @endif
    <div class="section">Décision du maître d'ouvrage</div>
    <p>Après visite des travaux, le maître d'ouvrage, <b>{{ $client?->displayName() }}</b>, déclare :</p>
    <table style="margin-bottom: 6pt;">
        <tr><td class="tick">{{ $reserves ? '' : 'X' }}</td><td style="padding: 2pt 6pt;">accepter la réception <b>sans réserve</b> ;</td></tr>
        <tr><td style="height: 4pt;"></td><td></td></tr>
        <tr><td class="tick">{{ $reserves ? 'X' : '' }}</td><td style="padding: 2pt 6pt;">accepter la réception <b>avec les réserves</b> suivantes{{ $reserves && $report->detail('reserves_deadline') ? ', à lever au plus tard le '.$date($report->detail('reserves_deadline')) : '' }} :</td></tr>
    </table>
    @if ($reserves)
        <div class="text" style="margin-left: 16pt;">@foreach ($paragraphs($report->recommendations) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @endif
    <p>La réception prend effet le <b>{{ $report->visit_date->format('d/m/Y') }}</b>. Elle fait courir la garantie de parfait achèvement (1 an), la garantie de bon fonctionnement (2 ans) et la garantie décennale (10 ans).</p>
    @if (trim((string) $report->findings) !== '')
        <div class="section">Observations</div>
        <div class="text">@foreach ($paragraphs($report->findings) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @endif
@else
    <div class="section">Constat</div>
    <div class="text">@foreach ($paragraphs($report->findings) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>

    @if (trim((string) $report->work_done) !== '')
        <div class="section">Travaux réalisés</div>
        <div class="text">@foreach ($paragraphs($report->work_done) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
    @endif
@endif

@if (in_array($kind, ['intervention', 'verification'], true) && trim((string) $report->recommendations) !== '')
    <div class="section">Préconisations</div>
    <div class="text">@foreach ($paragraphs($report->recommendations) as $p)<p>{!! nl2br(e(trim($p))) !!}</p>@endforeach</div>
@endif

@if (! empty($insurance['insurer']) && ($kind !== 'certificate' || $report->detail('works')))
    <div class="insurance">
        <b>Assurance décennale :</b> {{ $insurance['insurer'] }}@if (! empty($insurance['policy_number'])) — contrat n° {{ $insurance['policy_number'] }}@endif
        @if (! empty($insurance['coverage_area'])) — {{ $insurance['coverage_area'] }}@endif.
    </div>
@endif

@if ($kind === 'certificate')
    <p style="margin-top: 10pt;">Certificat établi pour servir et valoir ce que de droit.</p>
    <table width="100%" style="margin-top: 6pt; page-break-inside: avoid;">
        <tr>
            <td width="50%" style="vertical-align: top;">Fait à {{ $company['city'] }}, le {{ $date($report->detail('issued_on', $report->created_at ?? now())) }}.</td>
            <td width="50%" style="text-align: center; vertical-align: top;">
                <div class="label">Cachet et signature de l'entreprise</div>
                @if ($stamp)<img src="{{ $stamp }}" style="height: 30mm; margin-top: 3pt;" />@else<div style="height: 24mm;"></div>@endif
                <div class="small">{{ $company['trade_name'] }}</div>
            </td>
        </tr>
    </table>
@elseif ($kind === 'reception')
    <table width="100%" style="margin-top: 12pt; page-break-inside: avoid;">
        <tr>
            <td class="box" width="48%" style="vertical-align: top;">
                <table width="100%">
                    <tr><td class="label">Le maître d'ouvrage</td></tr>
                    <tr><td style="height: 24mm; vertical-align: middle;">@if ($clientSignature)<img src="{{ $clientSignature }}" style="height: 20mm;" />@endif</td></tr>
                    @if ($clientSignature)
                        <tr><td><b>{{ $report->detail('signature.name') }}</b><br><span class="small muted">Signé {{ $report->detail('signature.on_site') ? 'sur place' : 'en ligne' }} le {{ \App\Services\ReportService::signedAt($report)?->format('d/m/Y à H:i') }}</span></td></tr>
                    @else
                        <tr><td class="small muted">Nom, date et signature</td></tr>
                    @endif
                </table>
            </td>
            <td width="4%"></td>
            <td class="box" width="48%" style="vertical-align: top;">
                <table width="100%">
                    <tr><td class="label">L'entreprise</td></tr>
                    <tr><td style="height: 24mm; vertical-align: middle;">@if ($stamp)<img src="{{ $stamp }}" style="height: 22mm;" />@endif</td></tr>
                    <tr><td><b>{{ $company['trade_name'] }}</b><br><span class="small muted">Cachet et signature</span></td></tr>
                </table>
            </td>
        </tr>
    </table>
@endif

@if ($report->photos->isNotEmpty())
    <div class="section" style="margin-top: 16pt;">Photos</div>
    @if ($photoGroups['pairs'])
        <table width="100%">
            @foreach ($photoGroups['pairs'] as $pair)
                <tr>
                    @foreach ($pair as $photo)
                        <td width="50%" class="photo">
                            <div class="label" style="margin-bottom: 3pt;">{{ mb_strtoupper($photo->categoryLabel()) }}</div>
                            <img src="{{ $img($photo) }}" style="width: 86mm; border: 0.5pt solid #D5DDE1;" />
                            @if ($photo->caption)<div class="small" style="margin-top: 3pt;">{{ $photo->caption }}</div>@endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    @endif
    @if ($photoGroups['others']->isNotEmpty())
        <table width="100%">
            @foreach ($photoGroups['others']->chunk(2) as $row)
                <tr>
                    @foreach ($row as $photo)
                        <td width="50%" class="photo">
                            <img src="{{ $img($photo) }}" style="width: 86mm; border: 0.5pt solid #D5DDE1;" />
                            <div class="small" style="margin-top: 3pt;"><b>{{ $photo->categoryLabel() }}</b>{{ $photo->caption ? ' — '.$photo->caption : '' }}</div>
                        </td>
                    @endforeach
                    @if ($row->count() === 1)<td width="50%"></td>@endif
                </tr>
            @endforeach
        </table>
    @endif
@endif

@if ($kind === 'intervention')
    <p class="small muted" style="margin-top: 14pt;">Rapport établi par {{ $company['trade_name'] }} à la suite de son intervention du {{ $report->visit_date->format('d/m/Y') }}. Il peut être transmis à votre assurance habitation.</p>
@elseif ($kind === 'verification')
    <p class="small muted" style="margin-top: 14pt;">Rapport établi par {{ $company['trade_name'] }} à la suite de sa visite du {{ $report->visit_date->format('d/m/Y') }}. Il décrit l'état visible de la toiture à cette date, sans démontage ni sondage.</p>
@endif

</body>
</html>
