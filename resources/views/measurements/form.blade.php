@extends('layouts.app', ['title' => $measurement->exists ? 'Modifier le métré' : 'Nouveau métré'])

@php
    use App\Support\MaterialLibrary;
    $data = old() ? old() : ($measurement->data ?? []);
    $surfaces = array_values((array) ($data['surfaces'] ?? []));
    $openings = array_values((array) ($data['openings'] ?? []));
    $lengths = array_values((array) ($data['lengths'] ?? []));
    $chosen = collect((array) ($data['materials'] ?? []))->filter(fn ($m) => is_array($m) && (old() ? ! empty($m['on']) : true))->keyBy('key');
    $clientId = old('client_id', $measurement->client_id);
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $measurement->exists ? 'Modifier le métré' : 'Nouveau métré' }}</h1>
            <p>Saisissez les cotes en mètres (virgule acceptée). Les surfaces et les matériaux se calculent pendant la saisie.</p>
        </div>
    </div>

    @include('documents._errors')

    <form method="POST" action="{{ $measurement->exists ? route('measurements.update', $measurement) : route('measurements.store') }}"
        data-measure-form data-preview-url="{{ route('measurements.preview') }}" novalidate>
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
                            <option value="{{ $client->id }}" @selected((string) $clientId === (string) $client->id)>{{ $client->displayName() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="worksite_id">Adresse du chantier</label>
                    <select id="worksite_id" name="worksite_id" data-measure-worksite>
                        <option value="">Adresse du client</option>
                        @foreach ($clients as $client)
                            @foreach ($client->worksites as $worksite)
                                <option value="{{ $worksite->id }}" data-client="{{ $client->id }}" @selected((string) old('worksite_id', $measurement->worksite_id) === (string) $worksite->id)>{{ $worksite->label ?: trim($worksite->address.' '.$worksite->city) }}</option>
                            @endforeach
                        @endforeach
                    </select>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-head"><h2>Surfaces</h2></div>
            <p class="small muted" style="margin-top:0">Un bloc par pan de toit, pignon ou mur. Pan mesuré au sol : indiquez la pente, la surface réelle est calculée. Mesuré sur le rampant : laissez la pente vide.</p>
            <div data-rows="surfaces">
                @foreach ($surfaces as $i => $s)
                    @include('measurements._surface', ['i' => $i, 's' => $s])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="surfaces"><x-icon name="plus" /> Ajouter une surface</button>
        </div>

        <div class="card">
            <div class="card-head"><h2>Ouvertures à déduire</h2></div>
            <p class="small muted" style="margin-top:0">Fenêtres, portes, fenêtres de toit, cheminée… déduites de la surface choisie.</p>
            <div data-rows="openings">
                @foreach ($openings as $i => $o)
                    @include('measurements._opening', ['i' => $i, 'o' => $o, 'surfaces' => $surfaces])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="openings"><x-icon name="plus" /> Ajouter une ouverture</button>
        </div>

        <div class="card">
            <div class="card-head"><h2>Longueurs</h2></div>
            <p class="small muted" style="margin-top:0">Faîtage, égout et gouttières, rives, arêtiers, noues, descentes.</p>
            <div data-rows="lengths">
                @foreach ($lengths as $i => $l)
                    @include('measurements._length', ['i' => $i, 'l' => $l])
                @endforeach
            </div>
            <button type="button" class="btn btn-secondary btn-sm" data-add-row="lengths"><x-icon name="plus" /> Ajouter une longueur</button>
        </div>

        <div class="card">
            <div class="card-head"><h2>Matériaux à calculer</h2></div>
            <div class="field" style="max-width:14rem">
                <label for="margin">Marge de perte et de coupe (%)</label>
                <input id="margin" type="text" inputmode="decimal" name="margin" value="{{ $data['margin'] ?? '10' }}">
            </div>
            @foreach (MaterialLibrary::CATEGORIES as $category => $categoryLabel)
                @php $items = collect($materials)->where('category', $category); @endphp
                @if ($items->isNotEmpty())
                    <fieldset class="material-group">
                        <legend>{{ $categoryLabel }}</legend>
                        @foreach ($items as $key => $m)
                            @php $on = $chosen->has($key); @endphp
                            <div class="material-choice">
                                <input type="hidden" name="materials[{{ $key }}][key]" value="{{ $key }}">
                                <label class="check">
                                    <input type="checkbox" name="materials[{{ $key }}][on]" value="1" @checked($on)>
                                    <span>{{ $m['name'] }}<br><span class="small muted">
                                        {{ $m['mode'] === 'coverage'
                                            ? \App\Services\MeasurementCalculator::number($m['coverage']).($m['basis'] === 'length' ? ' ml' : ' m²').' par litre'
                                            : str_replace('.', ',', (string) $m['per']).' '.$m['unit'].($m['basis'] === 'length' ? ' par ml' : ' par m²') }}
                                        · {{ collect($m['applies'])->map(fn ($t) => $m['basis'] === 'length' ? MaterialLibrary::LENGTH_TYPES[$t] : MaterialLibrary::SURFACE_TYPES[$t])->implode(', ') }}
                                    </span></span>
                                </label>
                                @if ($m['mode'] === 'coverage')
                                    <label class="coats small">Couches <input type="text" inputmode="numeric" name="materials[{{ $key }}][coats]" value="{{ $chosen[$key]['coats'] ?? '' }}" placeholder="{{ $m['coats'] }}" aria-label="Nombre de couches : {{ $m['name'] }}"></label>
                                @endif
                            </div>
                        @endforeach
                    </fieldset>
                @endif
            @endforeach
            @if (auth()->user()->isAdmin())
                <p class="small muted">Quantités au m², rendements et conditionnements : <a href="{{ route('settings.materials') }}">Réglages → Matériaux</a>.</p>
            @endif
        </div>

        <div class="card measure-result-card">
            <div class="card-head"><h2>Résultat</h2><span class="small muted" data-measure-status role="status" aria-live="polite"></span></div>
            <div data-measure-result>@include('measurements._result', ['result' => $result])</div>
        </div>

        <div class="form-actions sticky-actions">
            <button class="btn" type="submit">Enregistrer le métré</button>
            <a class="btn btn-secondary" href="{{ $measurement->exists ? route('measurements.show', $measurement) : route('measurements.index') }}">Annuler</a>
        </div>
    </form>

    <template id="tpl-surfaces">@include('measurements._surface', ['i' => '__i__', 's' => ['type' => 'roof', 'shape' => 'rect', 'count' => '1', 'slope_unit' => 'deg']])</template>
    <template id="tpl-openings">@include('measurements._opening', ['i' => '__i__', 'o' => ['count' => '1'], 'surfaces' => $surfaces])</template>
    <template id="tpl-lengths">@include('measurements._length', ['i' => '__i__', 'l' => ['type' => 'eaves', 'count' => '1']])</template>
    <script src="{{ asset('js/measure.js') }}?v={{ filemtime(public_path('js/measure.js')) }}" defer></script>
@endsection
