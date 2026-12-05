@extends('layouts.app', ['title' => 'Simulation de couleur'])

@php
    $zones = \App\Support\ColorPalette::ZONES;
    $zoneGroups = \App\Support\ColorPalette::ZONE_GROUP;
    // Devis encore modifiable : la simulation rejoint son PDF, à côté de la photo d'origine.
    $toQuote = $quote && $quote->photosEditable();
@endphp

@section('content')
    <div class="page-head sim-head">
        <div>
            <h1>Simulation de couleur</h1>
            @if ($client)
                <p class="sim-where">{{ $client->displayName() }}@if ($quote) · devis {{ $quote->number ?? 'brouillon' }}@elseif ($worksite) · {{ $worksite->fullAddress() }}@endif</p>
            @endif
        </div>
    </div>

    <div class="sim" data-sim
         @if ($photo) data-src="{{ route('photos.file', [$photo, 'original']) }}?v={{ $photo->updated_at?->timestamp }}" data-save="{{ route('photos.simulation', $photo) }}" @endif
         data-save-new="{{ route('photos.simulator.store') }}"
         data-colors="{{ route('photos.colors.store') }}"
         data-mine="{{ json_encode($myColors, JSON_UNESCAPED_UNICODE) }}">
        @csrf
        {{-- Photo prise ou choisie sur la page (appareil photo ou galerie du téléphone). --}}
        <input class="visually-hidden" type="file" id="sim-file" accept="image/*" data-sim-file>

        <div class="sim-view">
            <div class="sim-stage" data-sim-stage>
                <canvas data-sim-canvas role="img" aria-label="Photo à colorer" @unless ($photo) hidden @endunless></canvas>
                @if ($photo)
                    <p class="sim-loading" data-sim-loading>Chargement de la photo…</p>
                @else
                    <div class="sim-loading sim-start" data-sim-loading>
                        <label class="btn sim-take" for="sim-file"><x-icon name="camera" /> Prendre ou choisir la photo</label>
                        <span class="small muted">Photo de la maison : appareil photo ou galerie.</span>
                    </div>
                @endif
            </div>
            <button type="button" class="sim-float sim-before" data-sim-before aria-pressed="false" disabled data-sim-with-photo @unless ($photo) hidden @endunless><x-icon name="eye" /> <span>Voir l'avant</span></button>
            <label class="sim-float sim-other" for="sim-file" data-sim-with-photo @unless ($photo) hidden @endunless><x-icon name="camera" /> Autre photo</label>
            <div class="sim-float sim-zoom" role="group" aria-label="Zoom" data-sim-with-photo @unless ($photo) hidden @endunless>
                <button type="button" data-sim-zoom="-1" title="Dézoomer"><x-icon name="minus" /><span class="visually-hidden">Dézoomer</span></button>
                <span data-sim-zoom-label>100 %</span>
                <button type="button" data-sim-zoom="1" title="Zoomer"><x-icon name="plus" /><span class="visually-hidden">Zoomer</span></button>
            </div>
        </div>
        <p class="sim-hint small" data-sim-hint aria-live="polite">{{ $photo ? 'Choisissez la zone, puis sa couleur, et touchez la zone sur la photo.' : 'Commencez par la photo : « Prendre ou choisir la photo ».' }}</p>

        <div class="sim-zones chips" role="group" aria-label="Zone à colorer">
            @foreach ($zones as $key => $label)
                <button type="button" class="chip sim-zone {{ $loop->first ? 'is-active' : '' }}" data-zone="{{ $key }}" data-group="{{ $zoneGroups[$key] }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">
                    <span class="sim-dot" data-zone-dot></span>{{ $label }}
                </button>
            @endforeach
        </div>

        <section class="sim-palette" aria-label="Nuancier">
            <div class="sim-tabs chips" role="group" aria-label="Nuancier">
                @foreach ($groups as $key => $group)
                    <button type="button" class="chip {{ $loop->first ? 'is-active' : '' }}" data-sim-tab="{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $group['label'] }}</button>
                @endforeach
                <button type="button" class="chip" data-sim-tab="mine" aria-pressed="false">Mes couleurs</button>
            </div>
            <p class="sim-current"><span class="sim-chip sim-chip-sm" data-sim-current-chip></span> <span data-sim-current>Toiture : choisissez une couleur</span></p>
            @foreach ($groups as $key => $group)
                <div class="sim-swatches" data-sim-panel="{{ $key }}" @unless ($loop->first) hidden @endunless>
                    @foreach ($group['colors'] as $color)
                        <button type="button" class="sim-swatch" data-hex="{{ $color['hex'] }}" data-name="{{ $color['name'] }}" data-ref="{{ $color['ref'] }}" title="{{ trim(($color['ref'] ?? '').' '.$color['name']) }}">
                            <span class="sim-chip" style="background: {{ $color['hex'] }}"></span>
                            @if ($color['ref'])<span class="sim-ref">{{ $color['ref'] }}</span>@endif
                            <span class="sim-name">{{ $color['name'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endforeach
            <div class="sim-mine" data-sim-panel="mine" hidden>
                <div class="sim-swatches" data-sim-mine></div>
                <p class="small muted" data-sim-mine-empty>Ajoutez ici les teintes de vos fournisseurs (tuiles, enduits, volets…) : elles restent dans le nuancier de toute l'équipe.</p>
                <form class="sim-add" data-sim-add>
                    <label class="sim-free" title="Couleur libre : appliquée tout de suite à la zone">
                        <input type="color" name="hex" value="#8E402A" data-sim-free>
                        <span>Couleur libre</span>
                    </label>
                    <input type="text" name="name" maxlength="40" placeholder="Nom (ex. Tuile Rouge vieilli)" aria-label="Nom de la couleur" required>
                    <input type="text" name="ref" maxlength="40" placeholder="Référence (facultatif)" aria-label="Référence de la couleur">
                    <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="plus" /> Ajouter à mes couleurs</button>
                </form>
            </div>
        </section>

        <div class="sim-toolbar" role="toolbar" aria-label="Outils">
            <button type="button" class="btn btn-secondary btn-sm is-active" data-tool="wand" aria-pressed="true"><x-icon name="magic-wand" /> Baguette</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tool="brush" aria-pressed="false"><x-icon name="paint-brush" /> Pinceau</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tool="erase" aria-pressed="false"><x-icon name="eraser" /> Gomme</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tool="move" aria-pressed="false"><x-icon name="hand" /> Déplacer</button>
            <button type="button" class="btn btn-secondary btn-sm" data-sim-undo disabled><x-icon name="undo" /> Annuler</button>
            <button type="button" class="btn btn-secondary btn-sm" data-sim-clear disabled><x-icon name="trash" /> Effacer la zone</button>
        </div>

        <div class="sim-settings">
            <label class="sim-range" data-sim-for="wand">Tolérance <input type="range" min="4" max="60" value="24" data-sim-tolerance aria-describedby="sim-tolerance-hint"></label>
            <label class="sim-range" data-sim-for="brush erase" hidden>Taille <input type="range" min="8" max="100" value="32" data-sim-size></label>
            <label class="sim-range">Relief / ombres <input type="range" min="0" max="150" value="100" data-sim-relief></label>
            <p class="small muted" id="sim-tolerance-hint" data-sim-for="wand">Tolérance : plus elle est haute, plus la baguette prend de teintes voisines.</p>
        </div>

        <form class="sim-actions" data-sim-save-form novalidate>
            @if ($photo)
                {{-- « Autre photo » : enregistrée chez le même client, sur le même chantier. --}}
                <input type="hidden" name="client_id" value="{{ $photo->client_id }}">
                <input type="hidden" name="worksite_id" value="{{ $photo->worksite_id }}">
            @elseif ($client)
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <p class="sim-who"><x-icon name="user" /> Enregistrer chez <strong>{{ $client->displayName() }}</strong></p>
                @if ($client->worksites->isNotEmpty())
                    <div class="field">
                        <label for="sim-worksite">Chantier</label>
                        <select id="sim-worksite" name="worksite_id">
                            <option value="">Sans chantier</option>
                            @foreach ($client->worksites as $site)
                                <option value="{{ $site->id }}" @selected($worksite?->id === $site->id)>{{ $site->fullAddress() }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            @else
                <fieldset class="sim-client" data-sim-client>
                    <legend>Enregistrer chez</legend>
                    <div data-sim-existing>
                        <div class="client-search">
                            <input type="search" placeholder="Rechercher : nom, téléphone, ville…" aria-label="Rechercher un client" autocomplete="off" data-client-search>
                            <div class="client-search-results" data-client-results hidden></div>
                        </div>
                        <select name="client_id" aria-label="Client" data-sim-client-select>
                            <option value="">Choisir le client…</option>
                            @foreach ($clients as $one)
                                <option value="{{ $one->id }}" data-search="{{ \App\Support\Search::index([$one->displayName(), $one->company_name, $one->first_name, $one->last_name, $one->email, $one->city, preg_replace('/\D/', '', (string) $one->phone)]) }}">{{ $one->displayName() }}{{ $one->city ? ' — '.$one->city : '' }}</option>
                            @endforeach
                        </select>
                        <select name="worksite_id" aria-label="Chantier" data-sim-worksite hidden></select>
                    </div>
                    <label class="sim-new-toggle"><input type="checkbox" name="new_client" value="1" data-sim-new-client> Nouveau client (pas encore dans l'application)</label>
                    <div class="sim-new" data-sim-new hidden>
                        <select name="civility" aria-label="Civilité">
                            <option value="">Civilité</option>
                            @foreach (\App\Models\Client::CIVILITIES as $civility)
                                <option value="{{ $civility }}">{{ $civility }}</option>
                            @endforeach
                        </select>
                        <input type="text" name="last_name" maxlength="80" placeholder="Nom" aria-label="Nom du client" autocomplete="off">
                        <input type="tel" name="phone" maxlength="30" placeholder="Téléphone (facultatif)" aria-label="Téléphone du client" autocomplete="off">
                    </div>
                    <script type="application/json" data-sim-worksites>@json($clients->mapWithKeys(fn ($one) => [$one->id => $one->worksites->map(fn ($site) => ['id' => $site->id, 'label' => $site->fullAddress()])->values()]))</script>
                </fieldset>
            @endif
            @if ($quote)
                <input type="hidden" name="quote_id" value="{{ $quote->id }}">
                <p class="small {{ $toQuote ? '' : 'muted' }}">{{ $toQuote ? 'Elle sera aussi ajoutée au PDF du devis, à côté de la photo d\'origine.' : 'Le devis est signé : son PDF ne change plus, la simulation sera rangée dans les photos du client.' }}</p>
            @endif
            <p class="alert alert-error small" data-sim-error role="alert" hidden></p>
            <div class="sim-buttons">
                <button type="submit" class="btn" data-sim-save disabled><x-icon name="download" /> Enregistrer</button>
                <button type="button" class="btn btn-secondary" data-sim-share hidden disabled><x-icon name="share" /> Partager</button>
                <button type="button" class="btn btn-secondary" data-sim-download disabled><x-icon name="download" /> Télécharger</button>
            </div>
            <p class="small muted">Enregistrer : la photo d'origine (catégorie « Avant ») et la simulation (« Simulation ») vont dans les photos du client. Partager : WhatsApp, SMS, email… depuis le téléphone, sans rien enregistrer. L'image porte la mention « Simulation non contractuelle » ; les couleurs à l'écran sont approchées.</p>
        </form>
    </div>
    <script src="{{ asset('js/simulate.js') }}?v={{ filemtime(public_path('js/simulate.js')) }}" defer></script>
@endsection
