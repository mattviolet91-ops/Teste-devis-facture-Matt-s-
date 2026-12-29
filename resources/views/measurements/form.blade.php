@extends('layouts.app', ['title' => $measurement->exists ? 'Modifier le métré' : 'Nouveau métré'])

@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\MaterialLibrary;
    $data = old() ? old() : ($measurement->data ?? []);
    $surfaces = array_values((array) ($data['surfaces'] ?? []));
    $openings = array_values((array) ($data['openings'] ?? []));
    $lengths = array_values((array) ($data['lengths'] ?? []));
    $scaffolds = array_values((array) ($data['scaffolds'] ?? []));
    $services = array_values((array) ($data['services'] ?? []));
    $extras = array_values(array_filter((array) ($data['extras'] ?? []), 'is_array'));
    $counts = (array) ($data['counts'] ?? []);
    $removalData = (array) ($data['removal'] ?? []);
    $chosen = collect((array) ($data['materials'] ?? []))->filter(fn ($m) => is_array($m) && (old() ? ! empty($m['on']) : true))->keyBy('key');
    $clientId = old('client_id', $measurement->client_id);
    // Prix d'achat et marge : réservés aux administrateurs (retirés de la page des autres comptes).
    $showCosts = (bool) auth()->user()->isAdmin();
    // Données du calcul (les mêmes que le serveur) et de l'affichage.
    $config = array_merge($calcConfig, [
        'library' => $showCosts ? $calcConfig['library'] : array_map(fn ($m) => array_merge($m, ['cost' => null]), $calcConfig['library']),
        'surfaceTotals' => MaterialLibrary::SURFACE_TOTALS,
        'showCosts' => $showCosts,
        'tax' => MaterialLibrary::priceTax(),
        'catalog' => (object) $catalog->mapWithKeys(fn ($item) => [$item->id => ['name' => $item->name, 'unit' => $item->unit, 'price' => $item->unit_price]])->all(),
    ]);
    $chosenDifficulty = (array) ($data['difficulty'] ?? []);
    // « 3 u par m² · Pan de toiture », « pureau 40 cm, largeur utile 25 cm · Pan de toiture »…
    $describe = function (array $m): string {
        $f = fn ($v, int $d = 2) => Calc::format((float) $v, $d);
        $text = match (true) {
            // Comptés d'après la tuile ou l'ardoise cochée ; la valeur des réglages sert sans elle.
            ($m['follow'] ?? null) === 'battens' => 'un liteau par rang de la tuile cochée (sinon '.$f($m['per']).' ml par m²)',
            ($m['follow'] ?? null) === 'verge' => 'une par rang de la tuile cochée (sinon '.$f($m['per']).' par ml)',
            ($m['follow'] ?? null) === 'ardoise' => 'un par ardoise cochée (sinon '.$f($m['per']).' par m²)',
            ($m['follow'] ?? null) === 'fixing' => 'rives, égout, faîtage, et la partie courante choisie, d\'après la tuile cochée (sinon '.$f($m['per']).' par m²)',
            $m['basis'] === 'fixed' => $f($m['per']).' '.$m['unit'].' par chantier',
            $m['basis'] === 'count' => $f($m['per']).' par pièce comptée',
            $m['mode'] === 'coverage' => $f($m['coverage']).($m['basis'] === 'length' ? ' ml' : ' m²').' par litre',
            $m['mode'] === 'rows' => 'pureau '.$f($m['pureau'] * 100, 1).' cm, largeur utile '.$f($m['width'] * 100, 1).' cm',
            $m['mode'] === 'sheets' => 'à la longueur des rampants, largeur utile '.$f($m['width']).' m',
            default => $f($m['per']).' '.$m['unit'].($m['basis'] === 'length' ? ' par ml' : ' par m²'),
        };
        $types = match ($m['basis']) {
            'count' => MaterialLibrary::COUNT_TYPES,
            'length' => MaterialLibrary::LENGTH_TYPES,
            default => MaterialLibrary::SURFACE_TYPES,
        };

        $where = collect($m['applies'])->map(fn ($t) => $types[$t] ?? $t)->implode(', ');

        return $text.($where !== '' ? ' · '.$where : '').(! empty($m['custom']) ? ' · mon matériau' : '');
    };
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $measurement->exists ? 'Modifier le métré' : 'Nouveau métré' }}</h1>
            <p>Saisissez les cotes en mètres (virgule acceptée) ou un petit calcul (4,20+3,15 ou 12×2). Le calcul se fait dans le téléphone, même sans réseau.</p>
        </div>
    </div>

    @include('documents._errors')

    <form method="POST" action="{{ $measurement->exists ? route('measurements.update', $measurement) : route('measurements.store') }}"
        data-measure-form data-offline="Métré" novalidate>
        @csrf
        @if ($measurement->exists) @method('PUT') @endif

        <div class="card">
            <div class="form-grid cols-2">
                <x-field name="title" label="Nom du métré" :value="$measurement->title" required placeholder="ex. Maison Dupont, toiture et pignons" class="span-2" />
                <div class="field">
                    <label for="client_id">Client (facultatif)</label>
                    <select id="client_id" name="client_id" data-measure-client>
                        <option value="">—</option>
                        @foreach ($clients as $client)
                            <option value="{{ $client->id }}" data-address="{{ $client->fullAddress() }}" @selected((string) $clientId === (string) $client->id)>{{ $client->displayName() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="worksite_id">Adresse du chantier</label>
                    <select id="worksite_id" name="worksite_id" data-measure-worksite>
                        <option value="">Adresse du client</option>
                        @foreach ($clients as $client)
                            @foreach ($client->worksites as $worksite)
                                <option value="{{ $worksite->id }}" data-client="{{ $client->id }}" data-address="{{ $worksite->fullAddress() }}" @selected((string) old('worksite_id', $measurement->worksite_id) === (string) $worksite->id)>{{ $worksite->label ?: trim($worksite->address.' '.$worksite->city) }}</option>
                            @endforeach
                        @endforeach
                    </select>
                </div>
                <label class="check small span-2"><input type="checkbox" data-calc-keyboard> <span>Clavier avec + − × ÷ dans les cases (pour taper un calcul sur le téléphone)</span></label>
            </div>
        </div>

        <div class="card" id="surfaces">
            <div class="card-head"><h2>Surfaces</h2></div>
            <p class="small muted" style="margin-top:0">Un bloc par pan de toit, pignon ou mur. Plus rapide : « Mesure automatique » mesure toit et façades à partir de l'adresse (relevé laser de l'IGN) ; « Modèle de toiture » crée les pans et les longueurs à partir des dimensions de la maison ; « Vue aérienne » mesure le toit sur la photo aérienne.</p>
            <div class="btn-row">
                <button type="button" class="btn btn-secondary btn-sm" data-open-sheet="aerial-dialog" data-aerial-start="auto"><x-icon name="scan" /> Mesure automatique</button>
                <button type="button" class="btn btn-secondary btn-sm" data-open-sheet="roof-template-dialog"><x-icon name="house" /> Modèle de toiture</button>
                <button type="button" class="btn btn-secondary btn-sm" data-open-sheet="aerial-dialog"><x-icon name="map-trifold" /> Vue aérienne</button>
                <button type="button" class="btn btn-secondary btn-sm" data-open-sheet="house3d-dialog"><x-icon name="cube" /> Voir en 3D</button>
            </div>
            {{-- Dimensions de la maison pour la 3D : posées par le modèle de toiture, la mesure automatique ou la 3D. --}}
            <input type="hidden" name="house" value="{{ old('house', json_encode($measurement->data['house'] ?? null)) }}" data-measure-house>
            @php $aerialImages = array_values(array_filter((array) old('aerial_images', []), fn ($img) => is_array($img) && str_starts_with((string) ($img['data'] ?? ''), 'data:image/jpeg;base64,'))); @endphp
            <div class="aerial-images" data-aerial-images @if (! $aerialImages) hidden @endif>
                @foreach ($aerialImages as $n => $img)
                    <figure class="aerial-image" data-aerial-image>
                        <img src="{{ $img['data'] }}" alt="Vue aérienne : {{ $img['caption'] ?? '' }}">
                        <figcaption class="small">Vue aérienne · {{ $img['caption'] ?? '' }} — gardée en enregistrant le métré. <button type="button" class="link-btn small" data-remove-aerial-image>Retirer</button></figcaption>
                        <input type="hidden" name="aerial_images[{{ $n }}][data]" value="{{ $img['data'] }}">
                        <input type="hidden" name="aerial_images[{{ $n }}][caption]" value="{{ $img['caption'] ?? '' }}">
                    </figure>
                @endforeach
            </div>
            <div data-rows="surfaces">
                @foreach ($surfaces as $i => $s)
                    @include('measurements._surface', ['i' => $i, 's' => $s])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="surfaces"><x-icon name="plus" /> Ajouter une surface</button>
        </div>

        <div class="card">
            <div class="card-head"><h2>Ouvertures</h2></div>
            <p class="small muted" style="margin-top:0">Fenêtres, portes, fenêtres de toit, cheminée… déduites de la surface choisie. Fenêtre de toit, cheminée et sortie de toit : leurs raccords sont comptés (raccord d'étanchéité, abergement et solin, tuile à douille).</p>
            {{-- Portes et fenêtres courantes ajoutées d'un geste ; une de plus à chaque touche. --}}
            <div class="quick-openings">
                <div class="field">
                    <label for="quick-surface">Ajouter d'un geste, déduit de</label>
                    <select id="quick-surface" data-quick-surface>
                        @foreach ($surfaces as $n => $s)
                            <option value="{{ $n + 1 }}">Surface {{ $n + 1 }}{{ ($s['label'] ?? '') !== '' ? ' — '.$s['label'] : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="chips chips-wrap" aria-label="Tailles courantes, largeur × hauteur en cm">
                    @foreach (MaterialLibrary::QUICK_OPENINGS as $q)
                        <button type="button" class="chip" data-quick-opening data-kind="{{ $q['kind'] }}" data-label="{{ $q['label'] }}" data-w="{{ str_replace('.', ',', (string) ($q['w'] / 100)) }}" data-h="{{ str_replace('.', ',', (string) ($q['h'] / 100)) }}"><x-icon name="plus" /> {{ $q['label'] }} <span class="muted">{{ $q['w'] }}×{{ $q['h'] }}</span></button>
                    @endforeach
                </div>
            </div>
            <div data-rows="openings">
                @foreach ($openings as $i => $o)
                    @include('measurements._opening', ['i' => $i, 'o' => $o, 'surfaces' => $surfaces])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="openings"><x-icon name="plus" /> Ajouter une ouverture</button>
        </div>

        <div class="card">
            <div class="card-head"><h2>Longueurs et zinguerie</h2></div>
            <p class="small muted" style="margin-top:0">Faîtage, égout et gouttières, rives, arêtiers, noues, descentes.</p>
            <div data-rows="lengths">
                @foreach ($lengths as $i => $l)
                    @include('measurements._length', ['i' => $i, 'l' => $l])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="lengths"><x-icon name="plus" /> Ajouter une longueur</button>
            <fieldset class="material-group counts-group">
                <legend>Pièces comptées</legend>
                <p class="small muted" style="margin-top:0">Laissez vide pour le calcul automatique : une descente par longueur « Descente », deux fonds par gouttière, pas d'angle ; deux abouts par faîtage (aucun sur un toit à 4 pans), une rencontre à chaque bout du faîtage qui rejoint des arêtiers, un about par arêtier. Corrigez si la maison est différente.</p>
                <div class="line-grid">
                    @foreach (MaterialLibrary::COUNT_INPUTS as $key)
                        <div class="field"><label for="counts-{{ $key }}">{{ MaterialLibrary::COUNT_TYPES[$key] }}</label><input id="counts-{{ $key }}" type="text" inputmode="numeric" name="counts[{{ $key }}]" value="{{ $counts[$key] ?? '' }}" data-count="{{ $key }}" placeholder="auto : {{ $result['counts'][$key] ?? 0 }}"></div>
                    @endforeach
                </div>
            </fieldset>
        </div>

        <div class="card" id="echafaudage">
            <div class="card-head"><h2>Échafaudage</h2></div>
            <p class="small muted" style="margin-top:0">Façades à équiper : longueur × hauteur. Le total sert aux prestations « Échafaudage (m²) » ou « Échafaudage (ml) ».</p>
            <div data-rows="scaffolds">
                @foreach ($scaffolds as $i => $f)
                    @include('measurements._scaffold', ['i' => $i, 'f' => $f])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="scaffolds"><x-icon name="plus" /> Ajouter une façade</button>
        </div>

        <div class="card">
            <div class="card-head"><h2>Dépose et déchets</h2></div>
            <p class="small muted" style="margin-top:0">Ancienne couverture à retirer : poids, volume, big bags et bennes, calculés sur la surface de toiture. Repris dans la mention des déchets du devis.</p>
            <div class="line-grid">
                <div class="field span-2"><label for="removal-kind">Couverture déposée</label>
                    <select id="removal-kind" name="removal[kind]" data-removal-kind>
                        <option value="">Pas de dépose</option>
                        @foreach ($removal as $key => $r)
                            <option value="{{ $key }}" data-kg="{{ Calc::format($r['kg']) }}" @selected(($removalData['kind'] ?? '') === $key)>{{ $r['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field"><label for="removal-kg">Poids (kg par m²)</label><input id="removal-kg" type="text" inputmode="decimal" name="removal[kg]" value="{{ $removalData['kg'] ?? '' }}" data-removal-kg placeholder="{{ isset($removal[$removalData['kind'] ?? '']) ? Calc::format($removal[$removalData['kind']]['kg']) : 'selon le type' }}"></div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><h2>Matériaux à calculer</h2></div>
            <div class="field" style="max-width:14rem">
                <label for="margin">Marge de perte et de coupe (%)</label>
                <input id="margin" type="text" inputmode="decimal" name="margin" value="{{ $data['margin'] ?? '10' }}">
            </div>
            {{-- Ensembles : une couverture et ses accessoires, la zinguerie… cochés d'un geste. --}}
            <div class="material-packs">
                <p class="small muted">Cochez d'un geste un ensemble, puis décochez ce qui ne sert pas :</p>
                <div class="chips chips-wrap">
                    @foreach (MaterialLibrary::PACKS as $packKey => $pack)
                        @php $packKeys = array_values(array_filter($pack['keys'], fn ($k) => isset($materials[$k]))); @endphp
                        @if ($packKeys)
                            <button type="button" class="chip" data-material-pack="{{ implode(' ', $packKeys) }}" data-pack-label="{{ $pack['label'] }}"><x-icon name="plus" /> {{ $pack['label'] }}</button>
                        @endif
                    @endforeach
                </div>
            </div>
            <p class="small muted">« En option » (sous un matériau coché) : la fourniture est proposée au client dans le devis, hors total, et n'est pas dans la liste de commande.</p>
            @foreach (MaterialLibrary::CATEGORIES as $category => $categoryLabel)
                @php
                    $items = collect($materials)->where('category', $category);
                    $picked = $items->keys()->intersect($chosen->keys())->count();
                @endphp
                @if ($items->isNotEmpty())
                    {{-- Catégorie repliée tant que rien n'y est coché : la page reste courte au téléphone. --}}
                    {{-- Ouverte : seulement les matériaux cochés, les autres derrière « Voir les autres ». --}}
                    <details class="material-group material-fold {{ $picked ? 'only-picked' : '' }}" data-material-group @if ($picked) open @endif>
                        <summary><span>{{ $categoryLabel }}</span> <span class="muted small" data-group-count>{{ $picked ? $picked.' choisi'.($picked > 1 ? 's' : '') : 'aucun' }}</span> <x-icon name="chevron-down" class="fold-chevron" /></summary>
                        @foreach ($items as $key => $m)
                            @php $on = $chosen->has($key); @endphp
                            <div class="material-choice {{ $on ? 'is-on' : '' }}" data-material="{{ $key }}">
                                <input type="hidden" name="materials[{{ $key }}][key]" value="{{ $key }}">
                                <label class="check">
                                    <input type="checkbox" name="materials[{{ $key }}][on]" value="1" @checked($on)>
                                    <span>{{ $m['name'] }}<br><span class="small muted">{{ $describe($m) }}</span></span>
                                </label>
                                <span class="material-extras">
                                    @if ($m['mode'] === 'coverage')
                                        <label class="coats small">Couches <input type="text" inputmode="numeric" name="materials[{{ $key }}][coats]" value="{{ $chosen[$key]['coats'] ?? '' }}" placeholder="{{ $m['coats'] }}" aria-label="Nombre de couches : {{ $m['name'] }}"></label>
                                    @endif
                                    @if (($m['follow'] ?? null) === 'fixing')
                                        {{-- Selon la pente, la zone de vent et la notice du fabricant (DTU). --}}
                                        <label class="coats small">Tuiles fixées
                                            <select name="materials[{{ $key }}][fixing]" aria-label="Tuiles fixées : {{ $m['name'] }}">
                                                @foreach (MaterialLibrary::FIXING as $rule => [$ruleLabel])
                                                    <option value="{{ $rule }}" @selected(($chosen[$key]['fixing'] ?? '') === $rule)>{{ $ruleLabel }}</option>
                                                @endforeach
                                            </select>
                                        </label>
                                    @endif
                                    {{-- Quantité saisie à la place du calcul (vide = calcul, affiché dans la case). --}}
                                    <label class="coats small qty-field">Quantité <input type="text" inputmode="decimal" name="materials[{{ $key }}][qty]" value="{{ $chosen[$key]['qty'] ?? '' }}" placeholder="auto" data-material-qty aria-label="Quantité à la place du calcul : {{ $m['name'] }} ({{ $m['unit'] }})"> <span class="muted">{{ $m['unit'] }}</span></label>
                                    <label class="check small option-check"><input type="checkbox" name="materials[{{ $key }}][option]" value="1" @checked(! empty($chosen[$key]['option'])) aria-label="En option : {{ $m['name'] }}"> <span>En option</span></label>
                                </span>
                            </div>
                        @endforeach
                        <button type="button" class="link-btn small material-more" data-material-more>{{ $picked ? 'Voir les '.($items->count() - $picked).' autres' : '' }}</button>
                    </details>
                @endif
            @endforeach
            {{-- Matériaux pas dans la liste : ajoutés à ce métré seulement (ou gardés dans « Mes matériaux »). --}}
            <fieldset class="material-group extras-group">
                <legend>Matériaux ajoutés à ce métré</legend>
                <p class="small muted" style="margin-top:0">Un matériau qui n'est pas dans la liste : nom, quantité et unité. Il va dans le devis (à votre prix de vente) et dans la liste de commande. Pour changer la quantité d'un matériau de la liste : case « Quantité » sous le matériau coché.</p>
                <div data-rows="extras">
                    @foreach ($extras as $i => $x)
                        @include('measurements._extra', ['i' => $i, 'x' => $x, 'showCosts' => $showCosts])
                    @endforeach
                </div>
                <button type="button" class="btn btn-secondary btn-sm" data-add-row="extras"><x-icon name="plus" /> Ajouter un matériau</button>
            </fieldset>
            @if ($showCosts)
                <p class="small muted">Vos propres matériaux, quantités au m², pureau, largeur utile, palettes et conditionnements, prix d'achat : <a href="{{ route('settings.materials') }}">Réglages → Matériaux</a>.</p>
            @endif
        </div>

        <div class="card">
            <div class="card-head"><h2>Prestations et temps de travail</h2></div>
            <p class="small muted" style="margin-top:0">Votre main d'œuvre, prise dans la bibliothèque de prestations : la quantité vient du métré (ex. traitement de toiture × surface de la toiture). Indiquez le temps par unité pour estimer la durée du chantier.</p>
            @if ($catalog->isEmpty())
                <p class="small muted">Aucune prestation dans la bibliothèque pour le moment.</p>
            @else
                <div data-rows="services">
                    @foreach ($services as $i => $v)
                        @include('measurements._service', ['i' => $i, 'v' => $v])
                    @endforeach
                </div>
                <button type="button" class="btn btn-secondary btn-sm" data-add-row="services"><x-icon name="plus" /> Ajouter une prestation</button>
                <div class="line-grid measure-crew">
                    <div class="field"><label for="team">Équipe (personnes)</label><input id="team" type="text" inputmode="numeric" name="team" value="{{ $data['team'] ?? '' }}" placeholder="2"></div>
                    <div class="field"><label for="day_hours">Heures par jour</label><input id="day_hours" type="text" inputmode="decimal" name="day_hours" value="{{ $data['day_hours'] ?? '' }}" placeholder="7"></div>
                </div>
                {{-- Chantier difficile : temps de main d'œuvre majoré (pourcentages dans Réglages → Matériaux). --}}
                <fieldset class="material-group difficulty-group">
                    <legend>Difficulté du chantier</legend>
                    <p class="small muted" style="margin-top:0">Le temps de main d'œuvre est majoré, et le devis peut ajouter la plus-value correspondante.</p>
                    @foreach ($difficulty as $key => $d)
                        <label class="check small"><input type="checkbox" name="difficulty[{{ $key }}]" value="1" data-difficulty="{{ $key }}" @checked(! empty($chosenDifficulty[$key]))> <span>{{ $d['label'] }} <span class="muted">(+{{ Calc::format($d['percent'], 1) }} %)</span></span></label>
                    @endforeach
                </fieldset>
            @endif
        </div>

        <div class="card measure-result-card" id="resultat">
            <div class="card-head"><h2>Résultat</h2></div>
            <div data-measure-result aria-live="polite">@include('measurements._result', ['result' => $result, 'catalog' => $catalog->keyBy('id'), 'library' => $library, 'showCosts' => $showCosts])</div>
        </div>

        <div class="form-actions sticky-actions measure-actions">
            <button class="btn" type="submit"><x-icon name="check" /> Enregistrer</button>
            <a class="btn btn-secondary" href="#resultat" data-goto-result><x-icon name="calculator" /> Résultat</a>
            <button class="btn btn-secondary" type="button" data-dictate hidden><x-icon name="microphone" /> <span data-dictate-label>Dicter</span></button>
            <button class="btn btn-secondary" type="button" data-laser hidden><x-icon name="ruler" /> <span data-laser-label>Télémètre</span></button>
            <a class="btn btn-secondary" href="{{ $measurement->exists ? route('measurements.show', $measurement) : route('measurements.index') }}">Annuler</a>
            {{-- Résumé toujours visible pendant la saisie : surfaces et nombre de matériaux. --}}
            <p class="small measure-summary" data-measure-summary aria-live="off"></p>
            <p class="small measure-status" data-measure-status role="status" aria-live="polite"></p>
        </div>
    </form>

    @include('measurements._template-dialog')
    @include('measurements._aerial-dialog')
    @include('measurements._slope-meter')
    @include('measurements._house3d-dialog', [
        'colorsUrl' => $measurement->exists && $measurement->client_id ? route('photos.simulator', ['client' => $measurement->client_id, 'metre' => $measurement->id]) : null,
    ])

    <template id="tpl-surfaces">@include('measurements._surface', ['i' => '__i__', 's' => ['type' => 'roof', 'shape' => 'rect', 'count' => '1', 'slope_unit' => 'deg']])</template>
    <template id="tpl-openings">@include('measurements._opening', ['i' => '__i__', 'o' => ['count' => '1', 'kind' => ''], 'surfaces' => $surfaces])</template>
    <template id="tpl-lengths">@include('measurements._length', ['i' => '__i__', 'l' => ['type' => 'eaves', 'count' => '1']])</template>
    <template id="tpl-scaffolds">@include('measurements._scaffold', ['i' => '__i__', 'f' => ['count' => '1']])</template>
    <template id="tpl-extras">@include('measurements._extra', ['i' => '__i__', 'x' => ['unit' => 'u'], 'showCosts' => $showCosts])</template>
    @if ($catalog->isNotEmpty())
        <template id="tpl-services">@include('measurements._service', ['i' => '__i__', 'v' => ['basis' => 'surface:roof']])</template>
    @endif
    <script type="application/json" id="measure-config">@json($config)</script>
    <link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v={{ filemtime(public_path('vendor/leaflet/leaflet.css')) }}">
    <script src="{{ asset('vendor/leaflet/leaflet.js') }}?v={{ filemtime(public_path('vendor/leaflet/leaflet.js')) }}" defer></script>
    <script src="{{ asset('js/measure-core.js') }}?v={{ filemtime(public_path('js/measure-core.js')) }}" defer></script>
    <script src="{{ asset('js/roof-auto.js') }}?v={{ filemtime(public_path('js/roof-auto.js')) }}" defer></script>
    <script src="{{ asset('js/aerial.js') }}?v={{ filemtime(public_path('js/aerial.js')) }}" defer></script>
    <script src="{{ asset('js/measure.js') }}?v={{ filemtime(public_path('js/measure.js')) }}" defer></script>
    <script src="{{ asset('js/house3d-core.js') }}?v={{ filemtime(public_path('js/house3d-core.js')) }}" defer></script>
    <script src="{{ asset('js/house3d-mesh.js') }}?v={{ filemtime(public_path('js/house3d-mesh.js')) }}" defer></script>
    <script src="{{ asset('js/house3d.js') }}?v={{ filemtime(public_path('js/house3d.js')) }}" defer></script>
    <script src="{{ asset('js/house3d-ui.js') }}?v={{ filemtime(public_path('js/house3d-ui.js')) }}" defer></script>
@endsection
