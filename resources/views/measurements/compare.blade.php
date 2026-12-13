@extends('layouts.app', ['title' => 'Comparer deux variantes'])

@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\MaterialLibrary;
    use App\Support\Money;
    $isAdmin = (bool) auth()->user()->isAdmin();
    $tax = MaterialLibrary::priceTax();
    $ra = $a['result'];
    $rb = $b ? $b['result'] : null;
    $qty = fn ($v, string $unit) => $v > 0 ? Calc::format($v).' '.$unit : '—';
    if ($rb) {
        $surfaceTypes = collect(array_keys(MaterialLibrary::SURFACE_TOTALS))->filter(fn ($t) => $ra['by_surface'][$t] > 0 || $rb['by_surface'][$t] > 0);
        $lengthTypes = collect(array_keys(MaterialLibrary::LENGTH_TYPES))->filter(fn ($t) => $ra['by_length'][$t] > 0 || $rb['by_length'][$t] > 0);
        $materialsA = collect($ra['materials'])->keyBy('key');
        $materialsB = collect($rb['materials'])->keyBy('key');
        $materialKeys = $materialsA->keys()->merge($materialsB->keys())->unique()->values();
        $diff = $b['price'] - $a['price'];
        $cost = fn (array $r) => (int) collect($r['materials'])->reject(fn ($m) => $m['option'])->sum(fn ($m) => (int) ($m['cost'] ?? 0));
    }
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Comparer deux variantes</h1>
            <p><a href="{{ route('measurements.show', $measurement) }}">{{ $measurement->title }}</a>{{ $measurement->client ? ' · '.$measurement->client->displayName() : '' }}</p>
        </div>
    </div>

    @include('documents._errors')

    <div class="card">
        @if ($candidates->isEmpty())
            <p style="margin-top:0">Aucun autre métré pour le moment. Pour comparer deux solutions (tuiles ou bac acier, avec ou sans isolation…), dupliquez ce métré puis modifiez la copie.</p>
            <form method="POST" action="{{ route('measurements.duplicate', $measurement) }}">
                @csrf
                <button class="btn" type="submit"><x-icon name="copy" /> Dupliquer ce métré</button>
            </form>
        @else
            <form method="GET" action="{{ route('measurements.compare', $measurement) }}" class="compare-pick">
                <div class="field">
                    <label for="compare-other">Comparer avec</label>
                    <select id="compare-other" name="avec">
                        @foreach ($candidates as $candidate)
                            <option value="{{ $candidate->id }}" @selected($other?->id === $candidate->id)>{{ $candidate->title }}{{ (int) $candidate->client_id === (int) $measurement->client_id && $candidate->client_id ? '' : ' (autre client)' }} — {{ $candidate->updated_at->format('d/m/Y') }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="btn" type="submit">Comparer</button>
            </form>
        @endif
    </div>

    @if ($rb)
        <div class="card compare-summary">
            <div class="card-head"><h2>Prix estimé {{ $tax }}</h2></div>
            <ul class="stat-list">
                <li><span><span class="compare-letter">A</span> {{ $measurement->title }}</span><strong>{{ Money::format($a['price']) }}</strong></li>
                <li><span><span class="compare-letter">B</span> {{ $other->title }}</span><strong>{{ Money::format($b['price']) }}</strong></li>
                <li class="remaining"><span>{{ $diff === 0 ? 'Même prix' : ($diff > 0 ? 'B coûte plus cher' : 'B coûte moins cher') }}</span><strong>{{ $diff === 0 ? '—' : ($diff > 0 ? '+ ' : '− ').Money::format(abs($diff)) }}{{ $a['price'] > 0 && $diff !== 0 ? ' ('.($diff > 0 ? '+' : '−').Calc::format(abs($diff) / $a['price'] * 100, 0).' %)' : '' }}</strong></li>
            </ul>
            <p class="small muted" style="margin-bottom:0">Prestations et fournitures reliées à votre bibliothèque, hors options.@if ($a['unpriced'] || $b['unpriced']) Sans prix de vente : {{ $a['unpriced'] }} fourniture(s) en A, {{ $b['unpriced'] }} en B (Réglages → Matériaux → « Prestation de la bibliothèque »).@endif</p>
        </div>

        <div class="card">
            <table class="compare-table">
                <thead>
                    <tr><th scope="col"></th><th scope="col" class="num"><span class="compare-letter">A</span><span class="compare-title">{{ $measurement->title }}</span></th><th scope="col" class="num"><span class="compare-letter">B</span><span class="compare-title">{{ $other->title }}</span></th></tr>
                </thead>
                <tbody>
                    @if ($surfaceTypes->isNotEmpty() || $lengthTypes->isNotEmpty())
                        <tr class="group"><th colspan="3" scope="rowgroup">Mesures</th></tr>
                        @foreach ($surfaceTypes as $type)
                            <tr><th scope="row">{{ MaterialLibrary::SURFACE_TOTALS[$type] }}</th><td class="num">{{ $qty($ra['by_surface'][$type], 'm²') }}</td><td class="num">{{ $qty($rb['by_surface'][$type], 'm²') }}</td></tr>
                        @endforeach
                        @foreach ($lengthTypes as $type)
                            <tr><th scope="row">{{ MaterialLibrary::LENGTH_TYPES[$type] }}</th><td class="num">{{ $qty($ra['by_length'][$type], 'ml') }}</td><td class="num">{{ $qty($rb['by_length'][$type], 'ml') }}</td></tr>
                        @endforeach
                    @endif

                    @if ($materialKeys->isNotEmpty())
                        <tr class="group"><th colspan="3" scope="rowgroup">Matériaux</th></tr>
                        @foreach ($materialKeys as $key)
                            @php $ma = $materialsA->get($key); $mb = $materialsB->get($key); $m = $ma ?? $mb; @endphp
                            <tr>
                                <th scope="row">{{ $m['name'] }}</th>
                                @foreach ([$ma, $mb] as $x)
                                    <td class="num">@if ($x){{ $qty($x['quantity'], $x['unit']) }}@if ($x['option'])<br><span class="badge badge-info">option</span>@endif @else — @endif</td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endif

                    <tr class="group"><th colspan="3" scope="rowgroup">Prix, temps et déchets</th></tr>
                    <tr><th scope="row">Prestations {{ $tax }}</th><td class="num">{{ Money::format($a['services']) }}</td><td class="num">{{ Money::format($b['services']) }}</td></tr>
                    <tr><th scope="row">Fournitures {{ $tax }}</th><td class="num">{{ Money::format($a['selling']) }}</td><td class="num">{{ Money::format($b['selling']) }}</td></tr>
                    <tr class="total-row"><th scope="row">Prix estimé {{ $tax }}</th><td class="num"><strong>{{ Money::format($a['price']) }}</strong></td><td class="num"><strong>{{ Money::format($b['price']) }}</strong></td></tr>
                    <tr><th scope="row">Temps de travail</th><td class="num">{{ $ra['time']['hours'] > 0 ? Calc::format($ra['time']['hours']).' h · '.Calc::format($ra['time']['days'], 1).' j' : '—' }}</td><td class="num">{{ $rb['time']['hours'] > 0 ? Calc::format($rb['time']['hours']).' h · '.Calc::format($rb['time']['days'], 1).' j' : '—' }}</td></tr>
                    <tr><th scope="row">Déchets de dépose</th><td class="num">{{ $ra['removal'] ? '≈ '.Calc::format($ra['removal']['weight'] / 1000, 1).' t' : '—' }}</td><td class="num">{{ $rb['removal'] ? '≈ '.Calc::format($rb['removal']['weight'] / 1000, 1).' t' : '—' }}</td></tr>
                    @if ($isAdmin && ($cost($ra) > 0 || $cost($rb) > 0))
                        <tr><th scope="row">Achat des matériaux <span class="badge">vous seul</span></th><td class="num">{{ Money::format($cost($ra)) }}</td><td class="num">{{ Money::format($cost($rb)) }}</td></tr>
                    @endif
                </tbody>
            </table>
        </div>

        <div class="card">
            <div class="card-head"><h2>Faire le devis</h2></div>
            @unless ($measurement->client_id)
                <p class="alert alert-info small">Choisissez d'abord le client du métré A (bouton « Modifier » du métré).</p>
            @endunless
            <div class="compare-actions">
                <form method="POST" action="{{ route('measurements.quote', $measurement) }}">
                    @csrf
                    <button class="btn btn-secondary" type="submit"><span class="compare-letter">A</span> Devis avec la variante A</button>
                </form>
                <form method="POST" action="{{ route('measurements.quote', $other) }}">
                    @csrf
                    <button class="btn btn-secondary" type="submit"><span class="compare-letter">B</span> Devis avec la variante B</button>
                </form>
                <form method="POST" action="{{ route('measurements.quote.variants', $measurement) }}">
                    @csrf
                    <input type="hidden" name="other" value="{{ $other->id }}">
                    <button class="btn" type="submit"><x-icon name="files" /> Faire les propositions au client</button>
                </form>
            </div>
            <p class="small muted" style="margin-bottom:0">« Faire les propositions au client » : deux devis complets (proposition A et proposition B), envoyés ensemble avec le même numéro et une lettre. Le client compare et en accepte une ; l'autre passe en « Non retenu ».</p>
        </div>
    @endif
@endsection
