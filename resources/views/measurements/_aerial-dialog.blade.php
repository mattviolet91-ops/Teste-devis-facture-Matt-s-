{{-- Vue aérienne : photos aériennes de l'IGN (Géoplateforme), contours et longueurs tracés au doigt (public/js/aerial.js). --}}
@php
    $address = $measurement->worksite?->fullAddress() ?: $measurement->client?->fullAddress();
    $lengthTypes = array_diff_key(\App\Support\MaterialLibrary::LENGTH_TYPES, ['downpipe' => true]);
@endphp
<dialog class="sheet sheet-tall aerial-sheet" id="aerial-dialog" aria-labelledby="aerial-title" data-aerial
    data-tiles="https://data.geopf.fr/wmts?SERVICE=WMTS&amp;REQUEST=GetTile&amp;VERSION=1.0.0&amp;LAYER=ORTHOIMAGERY.ORTHOPHOTOS&amp;STYLE=normal&amp;TILEMATRIXSET=PM&amp;FORMAT=image/jpeg&amp;TILEMATRIX={z}&amp;TILEROW={y}&amp;TILECOL={x}"
    data-cadastre="https://data.geopf.fr/wmts?SERVICE=WMTS&amp;REQUEST=GetTile&amp;VERSION=1.0.0&amp;LAYER=CADASTRALPARCELS.PARCELLAIRE_EXPRESS&amp;STYLE=PCI%20vecteur&amp;TILEMATRIXSET=PM&amp;FORMAT=image/png&amp;TILEMATRIX={z}&amp;TILEROW={y}&amp;TILECOL={x}"
    data-geocode="https://data.geopf.fr/geocodage/search" data-address="{{ $address }}">
    <div class="card-head">
        <h2 id="aerial-title">Vue aérienne</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <p class="small muted" style="margin-top:0">Photos aériennes de l'IGN. « Surface » : touchez chaque coin du toit vu de dessus. « Longueur » : touchez le début et la fin d'une gouttière, d'un faîtage, d'une rive… Précision d'un premier chiffrage : vérifiez sur place.</p>
    <form class="aerial-search" data-aerial-search role="search">
        <label class="visually-hidden" for="aerial-address">Adresse</label>
        <input id="aerial-address" type="search" value="{{ $address }}" placeholder="Adresse du chantier" autocomplete="off">
        <button class="btn btn-secondary" type="submit"><x-icon name="search" /> Chercher</button>
        <button class="btn btn-secondary" type="button" data-aerial-locate><x-icon name="navigation" /> Ma position</button>
    </form>
    <p class="small" data-aerial-status role="status" aria-live="polite"></p>
    <div class="chips" role="radiogroup" aria-label="Que mesurer ?" style="margin-bottom:.5rem">
        <label class="chip chip-radio"><input type="radio" name="aerial_mode" value="surface" checked data-aerial-mode> Surface</label>
        <label class="chip chip-radio"><input type="radio" name="aerial_mode" value="length" data-aerial-mode> Longueur</label>
    </div>
    <div class="aerial-map" data-aerial-map aria-label="Carte : touchez les points à mesurer"></div>
    <div class="aerial-tools">
        <button class="btn btn-secondary btn-sm" type="button" data-aerial-undo><x-icon name="undo" /> Annuler le dernier point</button>
        <button class="btn btn-secondary btn-sm" type="button" data-aerial-clear>Effacer le tracé</button>
        <label class="check small"><input type="checkbox" data-aerial-cadastre> <span>Contours du cadastre</span></label>
    </div>
    <p class="aerial-result" data-aerial-result aria-live="polite">Touchez au moins 3 coins du toit.</p>

    <div class="line-grid">
        <div class="field" data-aerial-only="length" hidden><label for="aerial-type">Type de longueur</label>
            <select id="aerial-type" data-aerial-type>
                @foreach ($lengthTypes as $key => $label)
                    <option value="{{ $key }}" @selected($key === 'eaves')>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field span-2"><label for="aerial-label">Repère</label><input id="aerial-label" type="text" data-aerial-label value="" maxlength="120" placeholder="ex. Pan sud, garage, façade rue"></div>
        <div class="field" data-aerial-only="length" hidden><label for="aerial-count">Nombre identiques</label><input id="aerial-count" type="text" inputmode="numeric" data-aerial-count value="1"></div>
        <div class="field"><label for="aerial-slope">Pente</label><input id="aerial-slope" type="text" inputmode="decimal" data-aerial-slope placeholder="ex. 35"></div>
        <div class="field"><label for="aerial-unit">Saisie de la pente</label>
            <select id="aerial-unit" data-aerial-unit><option value="deg">degrés (°)</option><option value="pct">pour cent (%)</option></select>
        </div>
    </div>
    <p class="small muted" data-aerial-only="length" hidden style="margin:.25rem 0 0">Gouttières et faîtage sont à plat. Rives, arêtiers et noues montent avec le toit : la pente donne leur vraie longueur.</p>
    <label class="check small" data-aerial-only="surface" style="margin:.5rem 0"><input type="checkbox" data-aerial-eaves> <span>Ajouter aussi le contour comme égouts (gouttières)</span></label>
    <label class="check small" style="margin:.5rem 0"><input type="checkbox" data-aerial-keep checked> <span>Garder l'image du tracé avec le métré (photo du chantier, imprimée en annexe du devis)</span></label>

    <div class="form-actions">
        <button class="btn" type="button" data-aerial-apply data-aerial-only="surface"><x-icon name="check" /> Créer la surface</button>
        <button class="btn" type="button" data-aerial-apply-length data-aerial-only="length" hidden><x-icon name="check" /> Ajouter la longueur</button>
        <button class="btn btn-secondary" type="button" data-aerial-done>Terminer</button>
    </div>
    <p class="small" data-aerial-added aria-live="polite"></p>
</dialog>
