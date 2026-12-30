@extends('layouts.app', ['title' => 'Métré'])

@php
    use App\Services\MeasurementCalculator as Calc;
    $isAdmin = (bool) auth()->user()->isAdmin();
    $hasServices = collect($result['services'])->contains(fn ($s) => $s['quantity'] > 0 && isset($catalog[$s['catalog_item_id']]));
    $hasMaterials = collect($result['materials'])->contains(fn ($m) => $m['quantity'] > 0);
    $hasSurfaces = collect($result['surfaces'])->sum('area') > 0;
    $hasOptions = collect($result['materials'])->contains('option', true) || collect($result['services'])->contains('option', true);

    // Après le chantier : quantité réelle, écart, et valeur conseillée pour les prochains métrés.
    $actuals = (array) ($measurement->data['actuals'] ?? []);
    $margin = 1 + $result['margin'] / 100;
    $compare = collect($result['materials'])->filter(fn ($m) => $m['quantity'] > 0)->map(function ($m) use ($actuals, $library, $margin) {
        $raw = trim((string) ($actuals[$m['key']] ?? ''));
        $actual = $raw !== '' ? Calc::number($raw) : null;
        $material = $library[$m['key']] ?? null;
        $suggest = null;
        $field = null;
        // Pas de conseil pour les quantités comptées d'après la tuile (rangs, plaques, liteaux, rives, crochets).
        if ($material && $actual > 0 && $m['base'] > 0 && ! in_array($m['mode'], ['rows', 'sheets', 'free'], true) && empty($m['follows']) && empty($m['manual']) && $material['basis'] !== 'fixed') {
            if ($m['mode'] === 'coverage') {
                $field = 'coverage';
                $suggest = $m['base'] * max(1, (int) $m['coats']) * $margin / $actual;
            } else {
                $field = 'per';
                $suggest = $material['basis'] === 'count' ? $actual / $m['base'] : $actual / ($m['base'] * $margin);
            }
            $current = (float) ($material[$field] ?? 0);
            // Pas de conseil si l'écart est minime (moins de 3 %).
            if ($current > 0 && abs($suggest - $current) / $current < 0.03) {
                $suggest = null;
            }
        }

        return $m + [
            'raw' => $raw,
            'actual' => $actual,
            'gap' => $actual !== null ? ($actual - $m['quantity']) / $m['quantity'] * 100 : null,
            'suggest' => $suggest !== null ? Calc::round($suggest, 3) : null,
            'field' => $field,
            'current' => $field ? (float) ($material[$field] ?? 0) : null,
            'per_unit' => $material ? ($material['basis'] === 'count' ? 'par pièce comptée' : ($material['basis'] === 'length' ? 'par ml' : 'par m²')) : '',
        ];
    });
    $filled = $compare->filter(fn ($m) => $m['actual'] !== null);
    // Copie d'un autre métré (variante) : comparaison directe avec l'original.
    $original = ! empty($measurement->data['copied_from'])
        ? \App\Models\Measurement::query()->visibleTo(auth()->user())->find((int) $measurement->data['copied_from'])
        : null;
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $measurement->title }}</h1>
            <p>
                @if ($measurement->client)
                    <a href="{{ route('clients.show', $measurement->client) }}">{{ $measurement->client->displayName() }}</a>{{ $measurement->worksite ? ' · '.($measurement->worksite->label ?: $measurement->worksite->city) : '' }}
                @else
                    Sans client
                @endif
                · mis à jour le {{ $measurement->updated_at->format('d/m/Y') }}
            </p>
        </div>
    </div>

    @include('documents._errors')

    <div class="action-bar">
        <button class="btn" type="button" data-open-sheet="quote-dialog"><x-icon name="file" /> Créer un devis</button>
        <a class="btn btn-secondary" href="{{ route('measurements.edit', $measurement) }}"><x-icon name="edit" /> Modifier</a>
        <a class="btn btn-secondary" href="{{ route('measurements.order', $measurement) }}"><x-icon name="truck" /> Liste de commande</a>
        <button class="btn btn-secondary" type="button" data-open-sheet="house3d-dialog"><x-icon name="cube" /> Voir en 3D</button>
        <form method="POST" action="{{ route('measurements.duplicate', $measurement) }}">
            @csrf
            <button class="btn btn-secondary" type="submit"><x-icon name="copy" /> Dupliquer</button>
        </form>
        <a class="btn btn-secondary" href="{{ route('measurements.compare', $original ? [$measurement, 'avec' => $original->id] : $measurement) }}"><x-icon name="files" /> {{ $original ? 'Comparer avec l\'original' : 'Comparer' }}</a>
        <form method="POST" action="{{ route('measurements.destroy', $measurement) }}" data-confirm="Supprimer ce métré ?">
            @csrf
            @method('DELETE')
            <button class="btn btn-secondary" type="submit"><x-icon name="trash" /> Supprimer</button>
        </form>
    </div>

    @include('measurements._roof-fix')

    <div class="card measure-result-card">
        <div class="card-head"><h2>Résultat</h2></div>
        @include('measurements._result', ['result' => $result, 'catalog' => $catalog, 'showCosts' => $isAdmin])
        @if ($result['lengths'])
            <details class="measure-detail">
                <summary>Détail des longueurs</summary>
                <ul class="stat-list">
                    @foreach ($result['lengths'] as $l)
                        <li><span>{{ $l['type_label'] }}{{ $l['label'] !== '' ? ' — '.$l['label'] : '' }}</span><strong>{{ Calc::format($l['total']) }} ml</strong></li>
                    @endforeach
                </ul>
            </details>
        @endif
    </div>

    @if ($quotes->isNotEmpty())
        <div class="card">
            <div class="card-head"><h2><x-icon name="quote" class="card-title-icon" /> Devis faits avec ce métré</h2></div>
            <ul class="stat-list">
                @foreach ($quotes as $quote)
                    <li>
                        <a href="{{ route('quotes.show', $quote) }}">{{ $quote->displayNumber() }} — {{ $quote->title ?: 'Sans objet' }}</a>
                        <span>@include('quotes._status') <strong>{{ \App\Support\Money::format($quote->total_ttc) }}</strong></span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <details class="card fold" id="photos" data-fold @if ($measurement->photos->isNotEmpty() || $errors->has('photos') || $errors->has('photos.*')) open @endif>
        <summary class="card-head">
            <h2><x-icon name="camera" class="card-title-icon" /> Photos cotées</h2>
            <span class="muted small">{{ $measurement->photos->count() }} photo(s) <x-icon name="chevron-down" class="fold-chevron" /></span>
        </summary>
        <p class="small muted" style="margin-top:0">Photographiez le toit, les pignons ou la zinguerie, puis « Modifier » → « Annoter » → outil « Cote » : tracez un trait d'un bout à l'autre et tapez la mesure. Les photos sont aussi rangées sur la fiche du client.</p>
        @error('photos')<div class="alert alert-error">{{ $message }}</div>@enderror
        @error('photos.*')<div class="alert alert-error">{{ $message }}</div>@enderror
        @if ($measurement->client)
            <form method="POST" action="{{ route('measurements.photos.upload', $measurement) }}" enctype="multipart/form-data" data-photo-upload>
                @csrf
                <div class="form-grid cols-2">
                    <div class="field">
                        <label for="measure-photo-category">Catégorie</label>
                        <select id="measure-photo-category" name="category">
                            @foreach (\App\Models\Photo::CATEGORIES as $key => $label)
                                <option value="{{ $key }}" @selected($key === 'avant')>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="measure-photo-caption">Légende (facultatif)</label>
                        <input id="measure-photo-caption" type="text" name="caption" maxlength="255" placeholder="ex. Pan nord, vue de la rue">
                    </div>
                    <div class="field span-2">
                        <label class="btn photo-pick" for="measure-photo-files"><x-icon name="camera" /> Prendre ou ajouter des photos</label>
                        <input id="measure-photo-files" class="visually-hidden" type="file" name="photos[]" accept="image/*" multiple data-photo-input>
                    </div>
                </div>
                <p class="small" data-photo-status role="status" aria-live="polite"></p>
                <noscript><button class="btn" type="submit">Envoyer</button></noscript>
            </form>
        @else
            <p class="alert alert-info small">Choisissez d'abord le client du métré (bouton « Modifier ») : les photos sont rangées sur sa fiche.</p>
        @endif
        @if ($measurement->photos->isNotEmpty())
            @include('photos._grid', ['photos' => $measurement->photos, 'manage' => true])
        @endif
    </details>

    @if ($compare->isNotEmpty())
        <details class="card fold" id="reel" data-fold @if ($filled->isNotEmpty()) open @endif>
            <summary class="card-head">
                <h2><x-icon name="check-circle" class="card-title-icon" /> Prévu et réel</h2>
                <span class="muted small" style="white-space:nowrap">{{ $filled->count() }} sur {{ $compare->count() }} <x-icon name="chevron-down" class="fold-chevron" /></span>
            </summary>
            <p class="small muted" style="margin-top:0">Après le chantier, indiquez ce qui a vraiment été utilisé, dans l'unité du calcul (pièces, ml, m², litres — pas en nombre de bidons ou de rouleaux). L'écart s'affiche, et les prochains métrés peuvent être ajustés.</p>
            <form method="POST" action="{{ route('measurements.actuals', $measurement) }}">
                @csrf
                @method('PUT')
                <table class="actuals-table">
                    <thead>
                        <tr><th scope="col">Matériau</th><th scope="col" class="num">Prévu</th><th scope="col" class="num">Réel</th><th scope="col" class="num">Écart</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($compare as $m)
                            <tr>
                                <th scope="row">{{ $m['name'] }}@if ($m['option']) <span class="badge badge-info">option</span>@endif</th>
                                <td class="num">{{ Calc::format($m['quantity']) }} {{ $m['unit'] }}</td>
                                <td class="num"><input type="text" inputmode="decimal" name="actuals[{{ $m['key'] }}]" value="{{ $m['raw'] }}" maxlength="20" aria-label="Réel : {{ $m['name'] }} ({{ $m['unit'] }})" placeholder="{{ $m['unit'] }}"></td>
                                <td class="num">
                                    @if ($m['gap'] !== null)
                                        <span class="{{ $m['gap'] > 2 ? 'actuals-gap-over' : ($m['gap'] < -2 ? 'actuals-gap-under' : '') }}">{{ $m['gap'] > 0 ? '+' : ($m['gap'] < 0 ? '−' : '') }}{{ Calc::format(abs($m['gap']), 0) }} %</span>
                                    @else
                                        <span class="muted">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="form-actions"><button class="btn" type="submit">Enregistrer le réel</button></div>
            </form>

            @php $tips = $compare->filter(fn ($m) => $m['suggest'] !== null); @endphp
            @if ($tips->isNotEmpty())
                <h3 class="measure-subtitle">Ajuster les prochains métrés</h3>
                <ul class="stat-list">
                    @foreach ($tips as $m)
                        <li>
                            <span>{{ $m['name'] }}<br><span class="muted small">
                                @if ($m['field'] === 'coverage')
                                    Rendement constaté : {{ Calc::format($m['suggest'], 2) }} {{ $m['base_unit'] }} par litre (réglé : {{ Calc::format($m['current'], 2) }})
                                @else
                                    Quantité constatée : {{ Calc::format($m['suggest'], 3) }} {{ $m['unit'] }} {{ $m['per_unit'] }} (réglée : {{ Calc::format($m['current'], 3) }})
                                @endif
                            </span></span>
                            @if ($isAdmin)
                                <form method="POST" action="{{ route('settings.materials.adjust') }}">
                                    @csrf
                                    <input type="hidden" name="key" value="{{ $m['key'] }}">
                                    <input type="hidden" name="value" value="{{ str_replace('.', ',', (string) $m['suggest']) }}">
                                    <button class="btn btn-secondary btn-sm" type="submit">Ajuster</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @unless ($isAdmin)
                    <p class="small muted">Le gérant peut ajuster ces valeurs dans Réglages → Matériaux.</p>
                @endunless
            @endif
        </details>
    @endif

    <dialog class="sheet" id="quote-dialog" aria-labelledby="quote-dialog-title">
        <form method="POST" action="{{ route('measurements.quote', $measurement) }}">
            @csrf
            <div class="card-head">
                <h2 id="quote-dialog-title">Créer un devis depuis ce métré</h2>
                <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
            </div>
            @unless ($measurement->client_id)
                <p class="alert alert-info small">Choisissez d'abord le client du métré (bouton « Modifier »).</p>
            @endunless
            <fieldset class="choice-list">
                <legend>Que mettre dans le devis ?</legend>
                <input type="hidden" name="with_services" value="0">
                <label class="check"><input type="checkbox" name="with_services" value="1" @checked($hasServices) @disabled(! $hasServices)> <span><strong>Prestations (main d'œuvre)</strong><br><span class="small muted">{{ $hasServices ? 'Quantités du métré, prix de votre bibliothèque.' : 'Aucune prestation choisie dans le métré.' }}</span></span></label>
                <input type="hidden" name="with_materials" value="0">
                <label class="check"><input type="checkbox" name="with_materials" value="1" @checked($hasMaterials) @disabled(! $hasMaterials)> <span><strong>Fournitures (matériaux)</strong><br><span class="small muted">{{ $hasMaterials ? 'Une ligne par matériau ; prix repris de la bibliothèque quand le matériau y est relié.' : 'Aucun matériau choisi dans le métré.' }}</span></span></label>
                @if (($result['time']['extra'] ?? 0) > 0 && $hasServices)
                    <input type="hidden" name="with_difficulty" value="0">
                    <label class="check"><input type="checkbox" name="with_difficulty" value="1" checked> <span><strong>Plus-value pour difficulté (+{{ Calc::format($result['time']['extra'], 1) }} %)</strong><br><span class="small muted">{{ ucfirst(implode(', ', $result['time']['extra_labels'])) }} : une ligne « forfait » sur la main d'œuvre, modifiable dans le devis.</span></span></label>
                @endif
                <input type="hidden" name="with_annex" value="0">
                <label class="check"><input type="checkbox" name="with_annex" value="1" @checked($hasSurfaces) @disabled(! $hasSurfaces)> <span><strong>Surfaces en annexe du PDF</strong><br><span class="small muted">Tableau des surfaces et des longueurs mesurées, sans prix, en fin de devis.</span></span></label>
            </fieldset>
            @if ($hasOptions)
                <p class="small muted">Les éléments « en option » deviennent des lignes « Option » : proposées au client, hors total.</p>
            @endif
            <p class="small muted">Durée des travaux et estimation des déchets sont remplies d'après le métré ; le détail du calcul est copié dans les notes internes du devis (jamais imprimées).</p>
            <div class="form-actions"><button class="btn" type="submit">Préparer le devis</button></div>
        </form>
    </dialog>

    @include('measurements._house3d-dialog', [
        'house' => $measurement->data['house'] ?? null,
        'openingRows' => array_values(array_filter((array) ($measurement->data['openings'] ?? []), 'is_array')),
        'surfaceRows' => $measurement->surfacesFor3d(),
        'saveUrl' => route('measurements.house', $measurement),
        'covering' => app(\App\Support\MaterialLibrary::class)->coveringOf((array) $measurement->data),
        'colorsUrl' => $measurement->client_id ? route('photos.simulator', ['client' => $measurement->client_id, 'metre' => $measurement->id]) : null,
    ])
    <script src="{{ asset('js/house3d-core.js') }}?v={{ filemtime(public_path('js/house3d-core.js')) }}" defer></script>
    <script src="{{ asset('js/house3d-mesh.js') }}?v={{ filemtime(public_path('js/house3d-mesh.js')) }}" defer></script>
    <script src="{{ asset('js/house3d.js') }}?v={{ filemtime(public_path('js/house3d.js')) }}" defer></script>
    <script src="{{ asset('js/house3d-ui.js') }}?v={{ filemtime(public_path('js/house3d-ui.js')) }}" defer></script>

    @if ($measurement->photos->isNotEmpty())
        @include('photos._annotator')
    @elseif ($measurement->client)
        <script src="{{ asset('js/photos.js') }}?v={{ filemtime(public_path('js/photos.js')) }}" defer></script>
    @endif
@endsection
