{{-- Vue aérienne : photos aériennes de l'IGN (Géoplateforme), contour du toit tracé au doigt (public/js/aerial.js). --}}
@php $address = $measurement->worksite?->fullAddress() ?: $measurement->client?->fullAddress(); @endphp
<dialog class="sheet sheet-tall aerial-sheet" id="aerial-dialog" aria-labelledby="aerial-title" data-aerial
    data-tiles="https://data.geopf.fr/wmts?SERVICE=WMTS&amp;REQUEST=GetTile&amp;VERSION=1.0.0&amp;LAYER=ORTHOIMAGERY.ORTHOPHOTOS&amp;STYLE=normal&amp;TILEMATRIXSET=PM&amp;FORMAT=image/jpeg&amp;TILEMATRIX={z}&amp;TILEROW={y}&amp;TILECOL={x}"
    data-cadastre="https://data.geopf.fr/wmts?SERVICE=WMTS&amp;REQUEST=GetTile&amp;VERSION=1.0.0&amp;LAYER=CADASTRALPARCELS.PARCELLAIRE_EXPRESS&amp;STYLE=PCI%20vecteur&amp;TILEMATRIXSET=PM&amp;FORMAT=image/png&amp;TILEMATRIX={z}&amp;TILEROW={y}&amp;TILECOL={x}"
    data-geocode="https://data.geopf.fr/geocodage/search" data-address="{{ $address }}">
    <div class="card-head">
        <h2 id="aerial-title">Vue aérienne</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <p class="small muted" style="margin-top:0">Photos aériennes de l'IGN. Cherchez l'adresse, puis touchez chaque coin du toit vu de dessus. La surface au sol et les longueurs s'affichent ; indiquez la pente pour obtenir la vraie surface. Précision d'un premier chiffrage : vérifiez sur place.</p>
    <form class="aerial-search" data-aerial-search role="search">
        <label class="visually-hidden" for="aerial-address">Adresse</label>
        <input id="aerial-address" type="search" value="{{ $address }}" placeholder="Adresse du chantier" autocomplete="off">
        <button class="btn btn-secondary" type="submit"><x-icon name="search" /> Chercher</button>
        <button class="btn btn-secondary" type="button" data-aerial-locate><x-icon name="navigation" /> Ma position</button>
    </form>
    <p class="small" data-aerial-status role="status" aria-live="polite"></p>
    <div class="aerial-map" data-aerial-map aria-label="Carte : touchez les coins du toit"></div>
    <div class="aerial-tools">
        <button class="btn btn-secondary btn-sm" type="button" data-aerial-undo>Annuler le dernier point</button>
        <button class="btn btn-secondary btn-sm" type="button" data-aerial-clear>Effacer</button>
        <label class="check small"><input type="checkbox" data-aerial-cadastre> <span>Contours du cadastre</span></label>
    </div>
    <p class="aerial-result" data-aerial-result aria-live="polite">Touchez au moins 3 coins du toit.</p>
    <div class="line-grid">
        <div class="field span-2"><label for="aerial-label">Repère</label><input id="aerial-label" type="text" data-aerial-label value="Toiture (vue aérienne)" maxlength="120"></div>
        <div class="field"><label for="aerial-slope">Pente</label><input id="aerial-slope" type="text" inputmode="decimal" data-aerial-slope placeholder="ex. 35"></div>
        <div class="field"><label for="aerial-unit">Saisie de la pente</label>
            <select id="aerial-unit" data-aerial-unit><option value="deg">degrés (°)</option><option value="pct">pour cent (%)</option></select>
        </div>
    </div>
    <label class="check small" style="margin:.5rem 0"><input type="checkbox" data-aerial-eaves> <span>Ajouter aussi le contour comme égouts (gouttières)</span></label>
    <div class="form-actions"><button class="btn" type="button" data-aerial-apply><x-icon name="check" /> Créer la surface</button></div>
</dialog>
