@extends('layouts.app', ['title' => 'Simulation de couleur'])

@php
    $zones = \App\Support\ColorPalette::ZONES;
    $cards = \App\Support\ColorPalette::CARDS;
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
         data-mine="{{ json_encode($myColors, JSON_UNESCAPED_UNICODE) }}"
         data-mode="{{ $photo ? 'photo' : ($mode ?? 'photo') }}">
        @csrf
        {{-- Photo prise ou choisie sur la page (appareil photo ou galerie du téléphone). --}}
        <input class="visually-hidden" type="file" id="sim-file" accept="image/*" data-sim-file>

        @unless ($photo)
            {{-- Simulation sur une photo de la maison, ou sur la maison en 3D (métré du client, ou dimensions saisies). --}}
            <div class="sim-modes chips" role="group" aria-label="Simuler sur">
                <button type="button" class="chip is-active" data-sim-mode="photo" aria-pressed="true"><x-icon name="camera" /> Sur une photo</button>
                <button type="button" class="chip" data-sim-mode="3d" aria-pressed="false"><x-icon name="cube" /> Maison 3D</button>
            </div>
            <div class="sim-3d" data-sim-3d data-sim-3d-only hidden
                 data-houses="{{ json_encode($houses ?? [], JSON_UNESCAPED_UNICODE) }}" data-house-selected="{{ $house ?? '' }}">
                <div class="h3d-view">
                    <canvas data-h3d-canvas role="img" aria-label="Maison en 3D : tournez-la d'un doigt"></canvas>
                    <canvas class="h3d-overlay" data-h3d-overlay aria-hidden="true"></canvas>
                    <p class="h3d-empty" data-h3d-empty hidden></p>
                </div>
                <p class="small h3d-info" data-h3d-info aria-live="polite"></p>
                <div class="btn-row h3d-tools">
                    @if (! empty($houses))
                        <select data-h3d-pick aria-label="Maison à colorer">
                            @foreach ($houses as $one)
                                <option value="{{ $one['id'] }}" @selected((string) ($house ?? '') === (string) $one['id'])>Métré : {{ $one['title'] }}</option>
                            @endforeach
                            <option value="">Autres dimensions…</option>
                        </select>
                    @endif
                    <select data-h3d-covering aria-label="Couverture du toit"></select>
                    <label class="check small"><input type="checkbox" data-h3d-cotes> <span>Cotes</span></label>
                    <button type="button" class="btn btn-secondary btn-sm" data-h3d-reset><x-icon name="refresh" /> Vue de départ</button>
                </div>
                <details class="h3d-dims" data-h3d-dims>
                    <summary>Dimensions de la maison</summary>
                    @include('measurements._house3d-fields')
                    <p class="alert alert-error small" data-h3d-problems role="alert" hidden></p>
                    <div class="btn-row"><button type="button" class="btn btn-sm" data-h3d-apply><x-icon name="cube" /> Voir la maison</button></div>
                    <p class="small muted">La maison d'un métré du client a ses vraies dimensions et ses fenêtres ; faites le métré (« Modèle de toiture » ou « Mesure automatique ») pour la retrouver ici.</p>
                </details>
            </div>
        @endunless

        <div class="sim-view" data-sim-photo-only>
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

        <section class="sim-palette" aria-label="Nuancier Unikalo">
            <div class="sim-palette-head">
                <h2 class="sim-palette-title">Nuancier Unikalo</h2>
                <input type="search" class="sim-search" placeholder="Chercher : 7016, anthracite…" aria-label="Chercher une teinte" autocomplete="off" data-sim-search>
            </div>
            <div class="sim-tabs chips" role="group" aria-label="Cartes du nuancier" data-sim-tabs>
                @foreach ($groups as $key => $group)
                    <button type="button" class="chip {{ $loop->first ? 'is-active' : '' }}" data-sim-tab="{{ $key }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}">{{ $group['label'] }}</button>
                @endforeach
                <button type="button" class="chip" data-sim-tab="mine" aria-pressed="false">Mes couleurs</button>
            </div>
            <p class="sim-current"><span class="sim-chip sim-chip-sm" data-sim-current-chip></span> <span data-sim-current>Toiture : choisissez une couleur</span></p>
            @foreach ($groups as $key => $group)
                <div class="sim-swatches" data-sim-panel="{{ $key }}" @unless ($loop->first) hidden @endunless>
                    @php $family = null; @endphp
                    @foreach ($group['colors'] as $color)
                        @if (($color['family'] ?? null) && $color['family'] !== $family)
                            @php $family = $color['family']; @endphp
                            <span class="sim-family" aria-hidden="true">{{ $family }}</span>
                        @endif
                        <button type="button" class="sim-swatch" data-hex="{{ $color['hex'] }}" data-name="{{ $color['name'] }}" data-ref="{{ $color['ref'] }}" title="{{ trim(($color['ref'] ?? '').' '.$color['name']) }}">
                            <span class="sim-chip" style="background: {{ $color['hex'] }}"></span>
                            @if ($color['ref'])<span class="sim-ref">{{ $color['ref'] }}</span>@endif
                            <span class="sim-name">{{ $color['name'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endforeach
            <div class="sim-swatches" data-sim-panel="search" hidden>
                <p class="small muted sim-no-match" data-sim-no-match hidden>Aucune teinte trouvée. Essayez la référence (ex. 7016) ou un mot du nom.</p>
            </div>
            <div class="sim-mine" data-sim-panel="mine" hidden>
                <div class="sim-swatches" data-sim-mine></div>
                <p class="small muted" data-sim-mine-empty>Ajoutez ici une teinte Unikalo d'une autre carte (Façade K'220, Unik'Colors, toiture…) : sa référence, son nom et sa couleur. Rangée dans sa carte, elle reste dans le nuancier de toute l'équipe.</p>
                <form class="sim-add" data-sim-add>
                    <label class="sim-free" title="Couleur libre : appliquée tout de suite à la zone">
                        <input type="color" name="hex" value="#8E402A" data-sim-free>
                        <span>Couleur libre</span>
                    </label>
                    <button type="button" class="btn btn-secondary btn-sm" data-sim-pick><x-icon name="eyedropper" /> Prendre sur une photo</button>
                    <input class="visually-hidden" type="file" accept="image/*" data-sim-pick-file aria-hidden="true" tabindex="-1">
                    <input type="text" name="ref" maxlength="40" placeholder="Référence (ex. UNIK-F2150)" aria-label="Référence de la teinte">
                    <input type="text" name="name" maxlength="40" placeholder="Nom de la teinte" aria-label="Nom de la teinte" required>
                    <select name="card" aria-label="Carte Unikalo">
                        <option value="">Sans carte</option>
                        @foreach ($cards as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="plus" /> Ajouter à mes couleurs</button>
                </form>
            </div>
            <p class="small muted sim-palette-note">Teintes RAL fabriquées par Unikalo. Les couleurs à l'écran sont approchées : validez la teinte sur le nuancier Unikalo.</p>
        </section>

        {{-- Couleur prise sur une photo de la carte de teintes : le blanc de la carte corrige la lumière. --}}
        <dialog class="sheet sheet-tall sim-pick" data-sim-pick-dialog aria-labelledby="sim-pick-title">
            <h2 id="sim-pick-title">Prendre la couleur sur la photo</h2>
            <p class="small" data-sim-pick-step>1. Touchez le blanc de la carte (à côté de la teinte).</p>
            <div class="sim-pick-stage"><canvas data-sim-pick-canvas role="img" aria-label="Photo de la carte de teintes"></canvas></div>
            <p class="sim-pick-result"><span class="sim-chip sim-chip-sm is-empty" data-sim-pick-chip></span> <span data-sim-pick-hex>Couleur : —</span></p>
            <div class="sim-pick-buttons">
                <button type="button" class="btn btn-secondary btn-sm" data-sim-pick-skip>Pas de blanc sur la photo</button>
                <button type="button" class="btn btn-secondary btn-sm" data-sim-pick-again>Recommencer</button>
                <button type="button" class="btn btn-secondary btn-sm" data-sim-pick-cancel>Annuler</button>
                <button type="button" class="btn btn-sm" data-sim-pick-use disabled>Utiliser cette couleur</button>
            </div>
            <p class="small muted">À la lumière du jour, sans flash. La couleur reste approchée : vérifiez-la sur la carte.</p>
        </dialog>

        <div class="sim-toolbar" role="toolbar" aria-label="Outils" data-sim-photo-only>
            <button type="button" class="btn btn-secondary btn-sm is-active" data-tool="wand" aria-pressed="true"><x-icon name="magic-wand" /> Baguette</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tool="brush" aria-pressed="false"><x-icon name="paint-brush" /> Pinceau</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tool="erase" aria-pressed="false"><x-icon name="eraser" /> Gomme</button>
            <button type="button" class="btn btn-secondary btn-sm" data-tool="move" aria-pressed="false"><x-icon name="hand" /> Déplacer</button>
            <button type="button" class="btn btn-secondary btn-sm" data-sim-undo disabled><x-icon name="undo" /> Annuler</button>
            <button type="button" class="btn btn-secondary btn-sm" data-sim-clear disabled><x-icon name="trash" /> Effacer la zone</button>
        </div>

        <div class="sim-settings" data-sim-photo-only>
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
                <p class="small {{ $toQuote ? '' : 'muted' }}" data-sim-photo-only>{{ $toQuote ? 'Elle sera aussi ajoutée au PDF du devis, à côté de la photo d\'origine.' : 'Le devis est signé : son PDF ne change plus, la simulation sera rangée dans les photos du client.' }}</p>
            @endif
            <p class="alert alert-error small" data-sim-error role="alert" hidden></p>
            <div class="sim-buttons">
                <button type="submit" class="btn" data-sim-save disabled><x-icon name="download" /> Enregistrer</button>
                <button type="button" class="btn btn-secondary" data-sim-share hidden disabled><x-icon name="share" /> Partager</button>
                <button type="button" class="btn btn-secondary" data-sim-download disabled><x-icon name="download" /> Télécharger</button>
            </div>
            <p class="small muted" data-sim-photo-only>Enregistrer : la photo d'origine (catégorie « Avant ») et la simulation (« Simulation ») vont dans les photos du client. Partager : WhatsApp, SMS, email… depuis le téléphone, sans rien enregistrer. L'image porte la mention « Simulation non contractuelle » ; les couleurs à l'écran sont approchées.</p>
            @unless ($photo)
                <p class="small muted" data-sim-3d-only hidden>Enregistrer : l'image de la maison en couleurs va dans les photos du client (catégorie « Simulation »), jamais dans un devis. Partager : WhatsApp, SMS, email… depuis le téléphone, sans rien enregistrer. L'image porte la mention « Simulation non contractuelle » ; les couleurs à l'écran sont approchées.</p>
            @endunless
        </form>
    </div>
    <script src="{{ asset('js/simulate.js') }}?v={{ filemtime(public_path('js/simulate.js')) }}" defer></script>
    @unless ($photo)
        <script src="{{ asset('js/house3d-core.js') }}?v={{ filemtime(public_path('js/house3d-core.js')) }}" defer></script>
        <script src="{{ asset('js/house3d-mesh.js') }}?v={{ filemtime(public_path('js/house3d-mesh.js')) }}" defer></script>
        <script src="{{ asset('js/house3d.js') }}?v={{ filemtime(public_path('js/house3d.js')) }}" defer></script>
        <script src="{{ asset('js/house3d-sim.js') }}?v={{ filemtime(public_path('js/house3d-sim.js')) }}" defer></script>
    @endunless
@endsection
