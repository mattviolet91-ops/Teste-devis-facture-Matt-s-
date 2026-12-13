@extends('settings.layout', ['title' => 'Matériaux'])

@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\LineInput;
    use App\Support\MaterialLibrary;
    $dec = fn ($v) => $v === null ? '' : str_replace('.', ',', (string) $v);
    $tax = MaterialLibrary::priceTax();
    // Tuiles et ardoises comptées à l'unité : vendues à la palette.
    $palletized = fn (string $key, array $m) => in_array($key, MaterialLibrary::COVERINGS, true) && $m['unit'] === 'u';
@endphp

@section('settings')
<form method="POST" action="{{ route('settings.materials') }}">
    @csrf
    @method('PUT')
    <div class="card">
        <div class="card-head"><h2><x-icon name="ruler" class="card-title-icon" /> Matériaux du métré</h2></div>
        <p class="muted small" style="margin-top:0">Valeurs courantes, à ajuster selon vos modèles et vos fournisseurs. « Par m² » ou « par ml » : quantité posée par mètre carré ou par mètre linéaire.
            Tuiles et ardoises : comptées rang par rang avec le pureau (partie visible) et la largeur utile. Peintures et traitements : rendement (m² par litre pour une couche).
            Le prix d'achat sert à calculer votre coût et votre marge ; relier un matériau à la bibliothèque reprend son prix de vente dans le devis.</p>
        @error('suppliers.*.email')<div class="alert alert-error">{{ $message }}</div>@enderror
        @foreach (MaterialLibrary::CATEGORIES as $category => $categoryLabel)
            <details class="fold material-settings" @if ($loop->first) open @endif>
                <summary class="card-head"><h3 class="measure-subtitle" style="margin:0">{{ $categoryLabel }}</h3><span class="muted small">{{ collect($materials)->where('category', $category)->count() }} matériaux <x-icon name="chevron-down" class="fold-chevron" /></span></summary>
                @foreach (collect($materials)->where('category', $category) as $key => $m)
                    @php
                        $p = "materials[$key]";
                        $base = $m['basis'] === 'length' ? 'ml' : ($m['basis'] === 'count' ? 'pièce comptée' : 'm²');
                        $costUnit = $m['pack'] ? $m['pack_label'] : ($m['mode'] === 'sheets' ? 'm²' : $m['unit']);
                    @endphp
                    <fieldset class="measure-row">
                        <legend class="small"><label class="check"><input type="checkbox" name="{{ $p }}[enabled]" value="1" @checked($m['enabled'])> <span><strong>{{ $m['name'] }}</strong> (proposé dans le métré)</span></label></legend>
                        <div class="line-grid">
                            <div class="field span-2"><label for="m-{{ $key }}-name">Nom</label><input id="m-{{ $key }}-name" type="text" name="{{ $p }}[name]" value="{{ $m['name'] }}" maxlength="120"></div>
                            @if ($m['mode'] === 'coverage')
                                <div class="field"><label for="m-{{ $key }}-coverage">Rendement ({{ $m['basis'] === 'length' ? 'ml' : 'm²' }} par litre)</label><input id="m-{{ $key }}-coverage" type="text" inputmode="decimal" name="{{ $p }}[coverage]" value="{{ $dec($m['coverage']) }}"></div>
                                <div class="field"><label for="m-{{ $key }}-coats">Couches</label><input id="m-{{ $key }}-coats" type="text" inputmode="numeric" name="{{ $p }}[coats]" value="{{ $m['coats'] }}"></div>
                            @elseif ($m['mode'] === 'rows')
                                <div class="field"><label for="m-{{ $key }}-pureau">Pureau (cm)</label><input id="m-{{ $key }}-pureau" type="text" inputmode="decimal" name="{{ $p }}[pureau]" value="{{ $dec(round((float) $m['pureau'] * 100, 1)) }}"></div>
                                <div class="field"><label for="m-{{ $key }}-width">Largeur utile (cm)</label><input id="m-{{ $key }}-width" type="text" inputmode="decimal" name="{{ $p }}[width]" value="{{ $dec(round((float) $m['width'] * 100, 1)) }}"></div>
                                <div class="field"><label for="m-{{ $key }}-per">Quantité au m² (si le pan n'a pas de dimensions)</label><input id="m-{{ $key }}-per" type="text" inputmode="decimal" name="{{ $p }}[per]" value="{{ $dec($m['per']) }}"></div>
                            @elseif ($m['mode'] === 'sheets')
                                <div class="field"><label for="m-{{ $key }}-width">Largeur utile d'une plaque (m)</label><input id="m-{{ $key }}-width" type="text" inputmode="decimal" name="{{ $p }}[width]" value="{{ $dec($m['width']) }}"></div>
                            @else
                                @php
                                    // Liteaux, tuiles de rive, crochets d'ardoise : comptés d'après la tuile cochée dans le métré.
                                    $follows = ['battens' => 'sans tuile comptée rang par rang', 'verge' => 'sans tuile comptée rang par rang', 'ardoise' => 'sans ardoise cochée', 'fixing' => 'sans tuile comptée rang par rang'][$m['follow'] ?? ''] ?? null;
                                @endphp
                                <div class="field"><label for="m-{{ $key }}-per">Quantité ({{ $m['unit'] }} par {{ $base }}){{ $follows ? ' — '.$follows : '' }}</label><input id="m-{{ $key }}-per" type="text" inputmode="decimal" name="{{ $p }}[per]" value="{{ $dec($m['per']) }}"></div>
                            @endif
                            @if (in_array($key, MaterialLibrary::COVERINGS, true))
                                <div class="field"><label for="m-{{ $key }}-min-slope">Pente minimale (%) — notice du fabricant</label><input id="m-{{ $key }}-min-slope" type="text" inputmode="decimal" name="{{ $p }}[min_slope]" value="{{ $dec($m['min_slope']) }}" placeholder="facultatif"></div>
                            @endif
                            @if ($palletized($key, $m))
                                @include('settings.materials._pallet', ['p' => $p, 'id' => 'm-'.$key, 'm' => $m, 'dec' => $dec])
                            @else
                                @if ($m['mode'] !== 'sheets')
                                    <div class="field"><label for="m-{{ $key }}-pack">Conditionnement ({{ $m['unit'] }}, vide = à l'unité)</label><input id="m-{{ $key }}-pack" type="text" inputmode="decimal" name="{{ $p }}[pack]" value="{{ $dec($m['pack']) }}"></div>
                                    <div class="field"><label for="m-{{ $key }}-pack-label">Nom du conditionnement</label><input id="m-{{ $key }}-pack-label" type="text" name="{{ $p }}[pack_label]" value="{{ $m['pack_label'] }}" placeholder="ex. pot de 15 L" maxlength="40"></div>
                                @endif
                                <div class="field"><label for="m-{{ $key }}-cost">Prix d'achat {{ $tax }} (€ par {{ $costUnit }})</label><input id="m-{{ $key }}-cost" type="text" inputmode="decimal" name="{{ $p }}[cost]" value="{{ $m['cost'] ? LineInput::money((int) $m['cost']) : '' }}" placeholder="facultatif"></div>
                            @endif
                            <div class="field span-2"><label for="m-{{ $key }}-catalog">Prestation de la bibliothèque (prix de vente dans le devis)</label>
                                <select id="m-{{ $key }}-catalog" name="{{ $p }}[catalog_item_id]">
                                    <option value="">— aucune (prix à saisir)</option>
                                    @foreach ($catalog as $item)
                                        <option value="{{ $item->id }}" @selected((int) $m['catalog_item_id'] === $item->id)>{{ $item->name }} ({{ \App\Support\Money::format($item->unit_price) }}{{ $item->unit ? ' / '.$item->unit : '' }})</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </fieldset>
                @endforeach
            </details>
        @endforeach
    </div>

    <div class="card" id="mes-materiaux">
        <div class="card-head"><h2><x-icon name="plus" class="card-title-icon" /> Mes matériaux</h2><span class="muted small">{{ count($custom) }} matériau{{ count($custom) > 1 ? 'x' : '' }}</span></div>
        <p class="muted small" style="margin-top:0">Vos propres matériaux, proposés dans le métré avec les autres (dans leur catégorie) : une tuile ou une ardoise de votre modèle (comptée rang par rang, liteaux, rives et fixations suivent), un produit au rendement, une pièce par m², par ml ou par pièce comptée, ou une quantité fixe par chantier.</p>
        @foreach ($errors->getMessages() as $field => $messages)
            @if (str_starts_with($field, 'custom.'))
                @foreach ($messages as $message)<div class="alert alert-error" role="alert">{{ $message }}</div>@endforeach
            @endif
        @endforeach
        @foreach ($custom as $key => $m)
            @php $missing = $incomplete[$key] ?? null; @endphp
            <details class="fold material-settings" @if ($missing || $errors->has("custom.$key")) open @endif>
                <summary class="card-head"><h3 class="measure-subtitle" style="margin:0">{{ $m['name'] }}</h3><span class="muted small">{{ MaterialLibrary::CATEGORIES[$m['category']] ?? '' }}{{ $m['enabled'] ? '' : ' · pas proposé' }}{{ $missing ? ' · à compléter' : '' }} <x-icon name="chevron-down" class="fold-chevron" /></span></summary>
                @if ($missing)
                    <p class="alert alert-warning small">Indiquez {{ $missing }} : en attendant, le métré compte 1 par défaut pour « {{ $m['name'] }} ».</p>
                @endif
                @include('settings.materials._custom', ['key' => $key, 'm' => $m, 'catalog' => $catalog, 'dec' => $dec])
            </details>
        @endforeach
        <details class="fold material-settings" id="nouveau-materiau" @if (! $custom || $errors->has('custom.new')) open @endif>
            <summary class="card-head"><h3 class="measure-subtitle" style="margin:0"><x-icon name="plus" /> Ajouter un matériau</h3><x-icon name="chevron-down" class="fold-chevron" /></summary>
            @include('settings.materials._custom', ['key' => 'new', 'm' => null, 'catalog' => $catalog, 'dec' => $dec])
            <p class="small muted">Remplissez le nom, puis « Enregistrer les matériaux ». Recommencez pour en ajouter d'autres.</p>
        </details>
    </div>

    <div class="card">
        <div class="card-head"><h2><x-icon name="trash" class="card-title-icon" /> Dépose : poids au m²</h2></div>
        <p class="muted small" style="margin-top:0">Pour estimer le poids et le volume des déchets quand l'ancienne couverture est retirée (big bags, bennes, mention « Déchets estimés » du devis).</p>
        <div class="line-grid">
            @foreach ($removal as $kind => $r)
                <div class="field"><label for="removal-{{ $kind }}">{{ $r['label'] }} (kg/m²)</label><input id="removal-{{ $kind }}" type="text" inputmode="decimal" name="removal[{{ $kind }}]" value="{{ $dec($r['kg']) }}"></div>
            @endforeach
        </div>
    </div>

    <div class="card" id="difficulte">
        <div class="card-head"><h2><x-icon name="warning" class="card-title-icon" /> Difficulté du chantier</h2></div>
        <p class="muted small" style="margin-top:0">Cochée dans un métré, chaque difficulté majore le temps de main d'œuvre de ce pourcentage (les majorations s'additionnent) ; le devis peut ajouter la plus-value correspondante. Pente minimale des couvertures : dans « Couverture » ci-dessus.</p>
        <div class="line-grid">
            @foreach ($difficulty as $key => $d)
                <div class="field"><label for="difficulty-{{ $key }}">{{ $d['label'] }} (+ %)</label><input id="difficulty-{{ $key }}" type="text" inputmode="decimal" name="difficulty[{{ $key }}]" value="{{ $dec($d['percent']) }}"></div>
            @endforeach
        </div>
    </div>

    <div class="card" id="fournisseurs">
        <div class="card-head"><h2><x-icon name="truck" class="card-title-icon" /> Fournisseurs</h2></div>
        <p class="muted small" style="margin-top:0">Pour envoyer une liste de commande par email depuis un métré (l'envoi se fait seulement quand vous appuyez sur « Envoyer »).</p>
        @for ($i = 0; $i < max(3, count($suppliers) + 1); $i++)
            <div class="line-grid supplier-row">
                <div class="field"><label for="supplier-{{ $i }}-name">Nom</label><input id="supplier-{{ $i }}-name" type="text" name="suppliers[{{ $i }}][name]" value="{{ old("suppliers.$i.name", $suppliers[$i]['name'] ?? '') }}" maxlength="120" placeholder="ex. Négoce matériaux, agence de Massy"></div>
                <div class="field"><label for="supplier-{{ $i }}-email">Email</label><input id="supplier-{{ $i }}-email" type="email" name="suppliers[{{ $i }}][email]" value="{{ old("suppliers.$i.email", $suppliers[$i]['email'] ?? '') }}" maxlength="160"></div>
            </div>
        @endfor
    </div>

    <div class="form-actions sticky-actions"><button class="btn" type="submit">Enregistrer les matériaux</button></div>
</form>
<form method="POST" action="{{ route('settings.materials.reset') }}" data-confirm="Rétablir toutes les valeurs par défaut des matériaux de la liste et des poids de dépose ? Vos propres matériaux et vos fournisseurs sont gardés.">
    @csrf
    <button class="btn btn-secondary" type="submit">Rétablir les valeurs par défaut</button>
</form>
<script src="{{ asset('js/materials.js') }}?v={{ filemtime(public_path('js/materials.js')) }}" defer></script>
@endsection
