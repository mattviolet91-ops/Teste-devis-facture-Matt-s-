{{-- Métré fait avec un ancien modèle de toiture (avant le 30 décembre 2026) : correction proposée, ou déjà faite.
     Attend : $measurement, $quotes, $fix, $overhang, $changes (RoofModelFix). --}}
@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\RoofModelFix;
    $done = (array) ($measurement->data['roof_fix'] ?? []);
    $fixedAt = isset($done['at']) ? \Illuminate\Support\Carbon::parse($done['at']) : null;
    // Devis encore modifiables faits avec les surfaces fausses.
    $toCheck = $quotes->filter(fn ($q) => $q->photosEditable() && (! $fixedAt || $q->created_at < $fixedAt));
@endphp
@if ($fix || $fixedAt)
    <details class="card fold" id="correction" @if (($fix && ! $fix['kept']) || session('roof_fixed')) open @endif>
        <summary class="card-head">
            <h2><x-icon :name="$fix ? 'warning' : 'check-circle'" class="card-title-icon" /> {{ $fix ? ($fix['ask'] ? 'Métré à vérifier' : 'Métré à corriger') : 'Métré corrigé' }}</h2>
            <span class="muted small">{{ $fixedAt ? 'le '.$fixedAt->format('d/m/Y') : ($fix['kept'] ? 'laissé tel quel' : '') }} <x-icon name="chevron-down" class="fold-chevron" /></span>
        </summary>

        @if ($fix)
            @if ($fix['ask'] && $overhang !== null)
                <p class="alert alert-success">Avec un débord de {{ Calc::format($overhang) }} m, ce métré est juste : rien à corriger.</p>
            @elseif ($fix['ask'])
                <p class="alert alert-warning">Fait avec « Modèle de toiture » avant le 30 décembre 2026, ce métré compte sans doute trop de toit. Il ne garde pas le débord : tapez-le pour voir la correction, rien ne change encore. (Fait avec « Mesure automatique » ? Touchez « Laisser tel quel ».)</p>
            @else
                <p class="alert alert-warning">Fait avec « Modèle de toiture » avant le 30 décembre 2026, ce métré a des surfaces fausses. Rien ne change tant que vous ne touchez pas « Corriger ce métré ».</p>
                @if ($overhang !== null)
                    <p>Avec un débord de {{ Calc::format($overhang) }} m. <a href="{{ route('measurements.show', $measurement) }}">Changer le débord</a></p>
                @endif
                <ul class="roof-fix-reasons">
                    @foreach ($fix['reasons'] as $reason)
                        <li>{{ $reason }}</li>
                    @endforeach
                </ul>
                <table class="compare-table">
                    <thead><tr><th scope="col"></th><th scope="col" class="num">Avant</th><th scope="col" class="num">Après</th></tr></thead>
                    <tbody>
                        @foreach ($changes['totals'] as [$name, $before, $after])
                            <tr><th scope="row">{{ $name }}</th><td class="num">{{ $before }}</td><td class="num"><strong>{{ $after }}</strong></td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($changes['items'])
                    <details class="measure-detail">
                        <summary>Matériaux, prestations et temps qui changent ({{ count($changes['items']) }})</summary>
                        <table class="compare-table">
                            <thead><tr><th scope="col"></th><th scope="col" class="num">Avant</th><th scope="col" class="num">Après</th></tr></thead>
                            <tbody>
                                @foreach ($changes['items'] as [$name, $before, $after])
                                    <tr><th scope="row">{{ $name }}</th><td class="num">{{ $before }}</td><td class="num"><strong>{{ $after }}</strong></td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </details>
                @endif
            @endif
            @if ($fix['ask'])
                <form method="GET" action="{{ route('measurements.show', $measurement) }}#correction" class="compare-pick">
                    <div class="field">
                        <label for="roof-fix-overhang">Débord de toit (m)</label>
                        <input id="roof-fix-overhang" type="text" inputmode="decimal" name="debord" value="{{ $overhang !== null ? Calc::format($overhang) : '' }}" maxlength="12" placeholder="ex. 0,30" required>
                        @if (request()->filled('debord') && $overhang === null)<span class="error">Tapez le débord en mètres, par exemple 0,30.</span>@endif
                    </div>
                    <button class="btn" type="submit">Voir la correction</button>
                </form>
            @endif
        @endif

        @if ($toCheck->isNotEmpty())
            <h3 class="measure-subtitle">Devis pas encore signés : à vérifier</h3>
            <p class="small muted">Faits avec les anciennes surfaces. Leurs quantités et leurs prix ne changent pas tout seuls.{{ $toCheck->contains('status', 'draft') ? ' Dans un brouillon, seule l\'annexe des surfaces suit le métré.' : '' }}</p>
            <ul class="stat-list">
                @foreach ($toCheck as $quote)
                    <li>
                        <a href="{{ route('quotes.show', $quote) }}">{{ $quote->displayNumber() }} — {{ $quote->title ?: 'Sans objet' }}</a>
                        <span>@include('quotes._status') <strong>{{ \App\Support\Money::format($quote->total_ttc) }}</strong></span>
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="action-bar roof-fix-actions">
            @if ($fix && ! $fix['ask'])
                <form method="POST" action="{{ route('measurements.fix', $measurement) }}">
                    @csrf
                    <input type="hidden" name="debord" value="{{ $overhang !== null ? Calc::format($overhang) : '' }}">
                    <button class="btn" type="submit"><x-icon name="check" /> Corriger ce métré</button>
                </form>
            @endif
            @if ($fix && ! $fix['kept'])
                <form method="POST" action="{{ route('measurements.fix', $measurement) }}">
                    @csrf
                    <input type="hidden" name="choix" value="laisser">
                    <button class="btn btn-secondary" type="submit">{{ $fix['ask'] && $overhang !== null ? 'Retirer le repère' : 'Laisser tel quel' }}</button>
                </form>
            @endif
            @if (RoofModelFix::undoable($measurement))
                <form method="POST" action="{{ route('measurements.fix', $measurement) }}">
                    @csrf
                    <input type="hidden" name="choix" value="annuler">
                    <button class="btn btn-secondary" type="submit"><x-icon name="undo" /> Revenir aux anciennes surfaces</button>
                </form>
            @endif
        </div>
    </details>
@endif
