{{-- Procès-verbal de réception : résumé à relire, puis signature du client. Attend : $report, $action (adresse du formulaire), $pdfUrl. --}}
@php
    use Illuminate\Support\Carbon;
    $company = app(\App\Services\Settings::class)->group('company');
    $quote = ($id = $report->detail('quote_id')) ? \App\Models\Quote::query()->find($id) : null;
    $reserves = (bool) $report->detail('reserves');
    $paragraphs = fn (?string $text) => collect(preg_split('/\R{2,}/', trim((string) $text)))->filter(fn ($p) => trim($p) !== '');
@endphp
<div class="card">
    <h2 style="margin-top:0">Procès-verbal de réception des travaux</h2>
    <p class="small muted" style="margin-top:0">Entre {{ $report->client->displayName() }} (maître d'ouvrage) et {{ $company['trade_name'] }} (entreprise){{ $report->address() ? ', pour les travaux au '.$report->address() : '' }}.</p>
    <h3>Travaux</h3>
    @foreach ($paragraphs($report->work_done) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
    @if ($quote || $report->detail('works_end'))
        <p class="small">{{ $quote ? 'Devis n° '.$quote->number : '' }}{{ $quote && $report->detail('works_end') ? ' · ' : '' }}{{ $report->detail('works_end') ? 'travaux terminés le '.Carbon::parse($report->detail('works_end'))->format('d/m/Y') : '' }}</p>
    @endif
    <h3>Décision</h3>
    <p><strong>{{ $reserves ? 'Réception avec réserves' : 'Réception sans réserve' }}</strong>, prononcée le {{ $report->visit_date->format('d/m/Y') }}.</p>
    @if ($reserves)
        @foreach ($paragraphs($report->recommendations) as $p)<p class="pre-line">{{ trim($p) }}</p>@endforeach
        @if ($report->detail('reserves_deadline'))<p class="small">Réserves levées au plus tard le {{ Carbon::parse($report->detail('reserves_deadline'))->format('d/m/Y') }}.</p>@endif
    @endif
    <p class="small muted">La réception fait courir la garantie de parfait achèvement (1 an), la garantie de bon fonctionnement (2 ans) et la garantie décennale (10 ans).</p>
    <a class="btn btn-secondary btn-sm" href="{{ $pdfUrl }}" target="_blank" rel="noopener"><x-icon name="pdf" /> Voir le PDF</a>
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><ul class="error-list">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif

<form method="POST" action="{{ $action }}" class="card" data-signature-form>
    @csrf
    <h2 style="margin-top:0">Signer le procès-verbal</h2>
    <p class="muted small">Votre signature électronique a la même valeur qu'une signature sur papier. La date et l'heure sont enregistrées.</p>
    <div class="field">
        <label for="name">Nom et prénom *</label>
        <input id="name" type="text" name="name" value="{{ old('name', $report->client?->contactName() ?: $report->client?->displayName()) }}" required maxlength="160" autocomplete="name">
    </div>
    <div class="field">
        <label>Signature *</label>
        <div class="signature-pad"><canvas data-signature-canvas aria-label="Zone de signature"></canvas></div>
        <button type="button" class="btn btn-secondary btn-sm" data-signature-clear>Effacer</button>
        <input type="hidden" name="signature" data-signature-input>
    </div>
    <label class="check"><input type="checkbox" name="agree" value="1" required>
        <span>J'ai visité les travaux et je prononce la réception <strong>{{ $reserves ? 'avec les réserves ci-dessus' : 'sans réserve' }}</strong>.</span></label>
    <div class="form-actions"><button class="btn" type="submit"><x-icon name="signature" /> Je signe le procès-verbal</button></div>
</form>

<script src="{{ asset('js/signature.js') }}?v={{ filemtime(public_path('js/signature.js')) }}" defer></script>
