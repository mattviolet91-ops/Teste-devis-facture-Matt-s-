@extends('layouts.app', ['title' => 'Simulation de couleur'])

@php
    $zones = \App\Support\ColorPalette::ZONES;
    $zoneGroups = \App\Support\ColorPalette::ZONE_GROUP;
@endphp

@section('content')
    <div class="page-head sim-head">
        <div>
            <h1>Simulation de couleur</h1>
            <p class="sim-where">{{ $photo->client->displayName() }}@if ($photo->worksite) · {{ $photo->worksite->fullAddress() }}@endif</p>
        </div>
    </div>

    <div class="sim" data-sim
         data-src="{{ route('photos.file', [$photo, 'original']) }}?v={{ $photo->updated_at?->timestamp }}"
         data-save="{{ route('photos.simulation', $photo) }}"
         data-colors="{{ route('photos.colors.store') }}"
         data-mine="{{ json_encode($myColors, JSON_UNESCAPED_UNICODE) }}">
        @csrf

        <div class="sim-view">
            <div class="sim-stage" data-sim-stage>
                <canvas data-sim-canvas role="img" aria-label="Photo du client à colorer"></canvas>
                <p class="sim-loading" data-sim-loading>Chargement de la photo…</p>
            </div>
            <button type="button" class="sim-float sim-before" data-sim-before aria-pressed="false" disabled><x-icon name="eye" /> <span>Voir l'avant</span></button>
            <div class="sim-float sim-zoom" role="group" aria-label="Zoom">
                <button type="button" data-sim-zoom="-1" title="Dézoomer"><x-icon name="minus" /><span class="visually-hidden">Dézoomer</span></button>
                <span data-sim-zoom-label>100 %</span>
                <button type="button" data-sim-zoom="1" title="Zoomer"><x-icon name="plus" /><span class="visually-hidden">Zoomer</span></button>
            </div>
        </div>
        <p class="sim-hint small" data-sim-hint aria-live="polite">Choisissez la zone, puis sa couleur, et touchez la zone sur la photo.</p>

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

        <div class="sim-actions">
            <button type="button" class="btn" data-sim-save disabled><x-icon name="download" /> Enregistrer dans les photos du client</button>
            <p class="small muted">La photo d'origine ne change pas : la simulation devient une nouvelle photo (catégorie « Simulation ») avec la mention « Simulation non contractuelle ». Les couleurs à l'écran sont approchées.</p>
        </div>
    </div>
    <script src="{{ asset('js/simulate.js') }}?v={{ filemtime(public_path('js/simulate.js')) }}" defer></script>
@endsection
