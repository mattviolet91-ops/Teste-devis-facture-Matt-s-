@extends('layouts.app', ['title' => $report->documentTitle()])

@php
    use App\Models\Report;
    use App\Services\ReportService;
    $kind = $report->kind();
    $client = $report->client;
    $phone = preg_replace('/\D/', '', (string) $client->phone);
    $whatsappPhone = preg_match('/^0\d{9}$/', $phone) ? '33'.substr($phone, 1) : $phone;
    $shareMessage = str_replace('{lien}', $report->publicUrl(), $message);
    $paragraphs = fn (?string $text) => collect(preg_split('/\R{2,}/', trim((string) $text)))->filter(fn ($p) => trim($p) !== '');
    $signedAt = ReportService::signedAt($report);
    $checked = $kind === 'verification' ? $report->checkedItems() : [];
    $toRepair = collect($checked)->whereIn('state', ['repair', 'urgent'])->count();
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $report->documentTitle() }}{{ $report->number ? ' '.$report->number : '' }}</h1>
            <p><span class="badge">{{ $report->title }}</span>
                <a href="{{ route('clients.show', $client) }}">{{ $client->displayName() }}</a>
                · {{ $report->visit_date->format('d/m/Y') }}
                @if ($kind === 'reception')
                    @if ($signedAt)<span class="badge badge-success">Signé le {{ $signedAt->format('d/m/Y') }}</span>@else<span class="badge badge-warning">À faire signer</span>@endif
                @endif
                @if ($report->sent_at)<span class="badge badge-success">Envoyé le {{ $report->sent_at->format('d/m') }}</span>@endif</p>
        </div>
        <div class="action-bar" style="margin:0">
            <a class="btn" href="{{ \App\Http\Controllers\PdfViewerController::link(route('reports.pdf', $report), $report->documentTitle().' du '.$report->visit_date->format('d/m/Y')) }}"><x-icon name="pdf" /> Voir le PDF</a>
            @unless ($report->isSigned())
                <a class="btn btn-secondary" href="{{ route('reports.edit', $report) }}">Modifier</a>
            @endunless
        </div>
    </div>

    @error('report')<div class="alert alert-error" role="alert">{{ $message }}</div>@enderror

    <div class="card">
        @if ($report->address())<p class="muted small" style="margin-top:0">{{ $report->address() }}</p>@endif

        @if ($kind === 'verification')
            @php $overall = $report->overall(); @endphp
            <p class="overall overall-{{ $overall }}"><strong>{{ Report::OVERALL[$overall] }}</strong></p>
            @if ($checked)
                <ul class="check-summary">
                    @foreach ($checked as $item)
                        <li><span class="state-badge state-{{ $item['state'] }}">{{ Report::STATES[$item['state']] }}</span> <strong>{{ $item['label'] }}</strong>@if ($item['comment']) <span class="muted">— {{ $item['comment'] }}</span>@endif</li>
                    @endforeach
                </ul>
            @else
                <p class="muted">Aucun point contrôlé pour le moment : touchez « Modifier ».</p>
            @endif
            @if (trim((string) $report->findings) !== '')
                <h2>Conclusion</h2>
                @foreach ($paragraphs($report->findings) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
            @endif
        @elseif ($kind === 'certificate')
            @if ($report->detail('maintenance'))
                <h2>Entretien du {{ $report->visit_date->format('d/m/Y') }}</h2>
                <ul>
                    @foreach ($report->detail('operations', []) as $operation)<li>{{ $operation }}</li>@endforeach
                    @foreach (\App\Services\ReportService::lines((string) $report->detail('operations_other')) as $operation)<li>{{ $operation }}</li>@endforeach
                </ul>
                @if ($report->detail('next_maintenance'))
                    <p>Prochain entretien conseillé : <strong>{{ $report->visit_date->copy()->addMonths((int) $report->detail('next_maintenance'))->locale('fr')->isoFormat('MMMM YYYY') }}</strong>.
                        @if ($report->detail('reminder_id'))<a href="{{ route('maintenance.index') }}">Voir le rappel</a>@endif</p>
                @endif
            @endif
            @if ($report->detail('works'))
                <h2>Travaux{{ $report->detail('works_start') ? ' du '.\Illuminate\Support\Carbon::parse($report->detail('works_start'))->format('d/m/Y').' au '.$report->visit_date->format('d/m/Y') : ' terminés le '.$report->visit_date->format('d/m/Y') }}</h2>
                @foreach ($paragraphs($report->work_done) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
            @endif
            @if ($refQuote || $refInvoice)
                <p class="small">@if ($refQuote)Devis <a href="{{ route('quotes.show', $refQuote) }}">{{ $refQuote->number }}</a>@endif{{ $refQuote && $refInvoice ? ' · ' : '' }}@if ($refInvoice)Facture <a href="{{ route('invoices.show', $refInvoice) }}">{{ $refInvoice->number }}</a>@endif</p>
            @endif
            <p class="small muted" style="margin-bottom:0">Certificat fait le {{ \Illuminate\Support\Carbon::parse($report->detail('issued_on', $report->created_at))->format('d/m/Y') }}.</p>
        @elseif ($kind === 'reception')
            <h2>Travaux réceptionnés</h2>
            @foreach ($paragraphs($report->work_done) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
            @if ($refQuote)<p class="small">Devis <a href="{{ route('quotes.show', $refQuote) }}">{{ $refQuote->number }}</a>@if ($report->detail('works_end')) · travaux terminés le {{ \Illuminate\Support\Carbon::parse($report->detail('works_end'))->format('d/m/Y') }}@endif</p>@endif
            <p><strong>{{ $report->detail('reserves') ? 'Réception avec réserves' : 'Réception sans réserve' }}</strong> le {{ $report->visit_date->format('d/m/Y') }}.</p>
            @if ($report->detail('reserves'))
                @foreach ($paragraphs($report->recommendations) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
                @if ($report->detail('reserves_deadline'))<p class="small">À lever au plus tard le {{ \Illuminate\Support\Carbon::parse($report->detail('reserves_deadline'))->format('d/m/Y') }}.</p>@endif
            @endif
        @else
            <h2>Constat</h2>
            @foreach ($paragraphs($report->findings) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
            @if (trim((string) $report->work_done) !== '')
                <h2>Travaux réalisés</h2>
                @foreach ($paragraphs($report->work_done) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
            @endif
        @endif

        @if (in_array($kind, ['intervention', 'verification'], true) && trim((string) $report->recommendations) !== '')
            <h2>Préconisations</h2>
            @foreach ($paragraphs($report->recommendations) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
        @endif
        @if (in_array($kind, ['certificate', 'reception'], true) && trim((string) $report->findings) !== '')
            <h2>Observations</h2>
            @foreach ($paragraphs($report->findings) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
        @endif
    </div>

    @if ($kind === 'verification')
        <div class="card">
            <div class="card-head"><h2><x-icon name="quote" class="card-title-icon" /> Devis des réparations</h2></div>
            @if ($repairQuote)
                <p style="margin-top:0">Devis préparé : <a href="{{ route('quotes.show', $repairQuote) }}">{{ $repairQuote->displayNumber() }}</a> ({{ mb_strtolower($repairQuote->statusLabel()) }}).</p>
            @elseif ($toRepair)
                <p class="small muted" style="margin-top:0">Un devis brouillon avec une ligne par point « À réparer » ou « Urgent » ({{ $toRepair }}), à chiffrer.</p>
                <form method="POST" action="{{ route('reports.quote', $report) }}">
                    @csrf
                    <button class="btn" type="submit"><x-icon name="quote" /> Faire le devis des réparations</button>
                </form>
            @else
                <p class="small muted" style="margin:0">Aucun point « À réparer » ou « Urgent » : rien à chiffrer.</p>
            @endif
        </div>
    @endif

    @if ($kind === 'reception')
        <div class="card" id="signature">
            <div class="card-head"><h2><x-icon name="signature" class="card-title-icon" /> Signature du client</h2></div>
            @if ($signedAt)
                <p style="margin:0">Signé par <strong>{{ $report->detail('signature.name') }}</strong> le {{ $signedAt->format('d/m/Y à H:i') }} ({{ $report->detail('signature.on_site') ? 'sur place' : 'en ligne' }}). Le procès-verbal ne se modifie plus.</p>
            @else
                <p class="small muted" style="margin-top:0">Le client relit et signe sur votre téléphone, ou en ligne avec le lien ci-dessous (WhatsApp, SMS ou email).</p>
                <a class="btn" href="{{ route('reports.on-site', $report) }}"><x-icon name="signature" /> Faire signer sur place</a>
            @endif
        </div>
    @endif

    @if ($report->photosEditable() || $report->photos->isNotEmpty())
        @include('documents._photos', ['document' => $report, 'route' => 'reports.photos'])
    @endif

    <div class="card" data-share data-track="{{ route('reports.shared', $report) }}">
        @csrf
        <h2>Envoyer au client</h2>
        <p class="muted small">{{ $kind === 'reception' && ! $signedAt ? 'Le lien ouvre le procès-verbal à signer, sans connexion.' : 'Le lien ouvre le PDF, sans connexion.' }} Message modifiable.</p>
        <div class="field">
            <label for="report-message">Message</label>
            <textarea id="report-message" rows="7" data-share-message>{{ $shareMessage }}</textarea>
        </div>
        <div class="share-buttons">
            <a class="btn" href="#" data-share-to="whatsapp" data-phone="{{ $whatsappPhone }}" @if (! $phone) aria-disabled="true" @endif><x-icon name="whatsapp" /> WhatsApp</a>
            <a class="btn" href="#" data-share-to="sms" data-phone="{{ $phone }}"><x-icon name="sms" /> SMS</a>
            <button class="btn btn-secondary" type="button" data-share-to="copy"><x-icon name="copy" /> Copier</button>
        </div>
    </div>

    <form method="POST" action="{{ route('reports.email', $report) }}" class="card">
        @csrf
        <h2>Par email (PDF joint)</h2>
        @if ($mailConfigured)
            <div class="form-grid">
                <x-field name="to" label="Adresse email" type="email" :value="$client->email" required />
                <x-field name="message" label="Message" type="textarea" rows="7" :value="$message" required hint="{lien} est remplacé par le lien du document." />
            </div>
            <div class="action-bar"><button class="btn" type="submit"><x-icon name="send" /> Envoyer</button></div>
        @else
            <p class="muted" style="margin:0">L'envoi d'emails n'est pas encore configuré (Réglages → Emails). Utilisez WhatsApp, SMS ou Copier ci-dessus.</p>
        @endif
    </form>

    @unless ($report->isSigned())
        <form method="POST" action="{{ route('reports.destroy', $report) }}" data-confirm="Supprimer ce document ? Les photos restent sur la fiche du client.">
            @csrf
            @method('DELETE')
            <button class="btn btn-secondary" type="submit"><x-icon name="trash" /> Supprimer</button>
        </form>
    @endunless
@endsection
