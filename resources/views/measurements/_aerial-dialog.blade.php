{{-- Vue aérienne : photos aériennes de l'IGN (Géoplateforme), contours et longueurs tracés au doigt (public/js/aerial.js) ;
     mesure automatique d'un bâtiment touché : contour BD TOPO et relevé laser LiDAR HD de l'IGN (public/js/roof-auto.js). --}}
@php
    $address = $measurement->worksite?->fullAddress() ?: $measurement->client?->fullAddress();
    $lengthTypes = array_diff_key(\App\Support\MaterialLibrary::LENGTH_TYPES, ['downpipe' => true]);
@endphp
<dialog class="sheet sheet-tall aerial-sheet" id="aerial-dialog" aria-labelledby="aerial-title" data-aerial
    data-tiles="https://data.geopf.fr/wmts?SERVICE=WMTS&amp;REQUEST=GetTile&amp;VERSION=1.0.0&amp;LAYER=ORTHOIMAGERY.ORTHOPHOTOS&amp;STYLE=normal&amp;TILEMATRIXSET=PM&amp;FORMAT=image/jpeg&amp;TILEMATRIX={z}&amp;TILEROW={y}&amp;TILECOL={x}"
    data-cadastre="https://data.geopf.fr/wmts?SERVICE=WMTS&amp;REQUEST=GetTile&amp;VERSION=1.0.0&amp;LAYER=CADASTRALPARCELS.PARCELLAIRE_EXPRESS&amp;STYLE=PCI%20vecteur&amp;TILEMATRIXSET=PM&amp;FORMAT=image/png&amp;TILEMATRIX={z}&amp;TILEROW={y}&amp;TILECOL={x}"
    data-geocode="https://data.geopf.fr/geocodage/search" data-address="{{ $address }}"
    data-buildings="https://data.geopf.fr/wfs/ows" data-elevation="https://data.geopf.fr/wms-r/wms">
    <div class="card-head">
        <h2 id="aerial-title">Vue aérienne</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <p class="small muted" style="margin-top:0">Photos aériennes de l'IGN. « Automatique » : touchez la maison, elle est mesurée toute seule. « Surface » : touchez chaque coin du toit vu de dessus. « Longueur » : touchez le début et la fin d'une gouttière, d'un faîtage, d'une rive… Précision d'un premier chiffrage : vérifiez sur place.</p>
    <form class="aerial-search" data-aerial-search role="search">
        <label class="visually-hidden" for="aerial-address">Adresse</label>
        <input id="aerial-address" type="search" value="{{ $address }}" placeholder="Adresse du chantier" autocomplete="off">
        <button class="btn btn-secondary" type="submit"><x-icon name="search" /> Chercher</button>
        <button class="btn btn-secondary" type="button" data-aerial-locate><x-icon name="navigation" /> Ma position</button>
    </form>
    <p class="small" data-aerial-status role="status" aria-live="polite"></p>
    <div class="chips chips-wrap" role="radiogroup" aria-label="Que mesurer ?" style="margin-bottom:.5rem">
        <label class="chip chip-radio"><input type="radio" name="aerial_mode" value="auto" data-aerial-mode> Automatique</label>
        <label class="chip chip-radio"><input type="radio" name="aerial_mode" value="surface" checked data-aerial-mode> Surface</label>
        <label class="chip chip-radio"><input type="radio" name="aerial_mode" value="length" data-aerial-mode> Longueur</label>
    </div>
    <div class="aerial-map" data-aerial-map aria-label="Carte : touchez les points à mesurer"></div>
    <div class="aerial-tools">
        <button class="btn btn-secondary btn-sm" type="button" data-aerial-undo data-aerial-hide="auto"><x-icon name="undo" /> Annuler le dernier point</button>
        <button class="btn btn-secondary btn-sm" type="button" data-aerial-clear data-aerial-hide="auto">Effacer le tracé</button>
        <label class="check small"><input type="checkbox" data-aerial-cadastre> <span>Contours du cadastre</span></label>
    </div>
    <p class="aerial-result" data-aerial-result data-aerial-hide="auto" aria-live="polite">Touchez au moins 3 coins du toit.</p>

    {{-- Mesure automatique : résultat modifiable avant de l'ajouter au métré. --}}
    <div class="auto-measure" data-aerial-only="auto" hidden>
        <div class="auto-result" data-auto-result aria-live="polite"><p class="small muted">Touchez le toit de la maison : elle est entourée puis mesurée avec le contour et le relevé laser de l'IGN (un point tous les 50 cm).</p></div>
        <div data-auto-fields hidden>
            <div class="line-grid">
                <div class="field"><label for="auto-kind">Forme du toit</label>
                    <select id="auto-kind" data-auto-kind>
                        <option value="gable2">2 pans</option>
                        <option value="hip3">3 pans (une croupe)</option>
                        <option value="hip4">4 pans (croupes)</option>
                        <option value="shed">1 pan (appentis)</option>
                        <option value="flat">Toit plat</option>
                        <option value="tower">Tour ronde (toit en cône)</option>
                        <option value="complex">Un pan par ligne (toit découpé)</option>
                    </select>
                </div>
                <div class="field"><label for="auto-slope">Pente (°)</label><input id="auto-slope" type="text" inputmode="decimal" data-auto-slope placeholder="ex. 35"></div>
                <div class="field"><label for="auto-overhang">Débord de toit (m)</label><input id="auto-overhang" type="text" inputmode="decimal" data-auto-overhang placeholder="ex. 0,40"></div>
                <div class="field"><label for="auto-wall">Hauteur des murs (m)</label><input id="auto-wall" type="text" inputmode="decimal" data-auto-wall placeholder="ex. 3"></div>
            </div>
            <button type="button" class="link-btn small slope-measure" data-slope-measure="[data-auto-slope]" hidden><x-icon name="crosshair" /> Mesurer la pente avec le téléphone</button>
            {{-- Pans et lucarnes à mesurer : tous au départ ; cochés ici ou touchés sur la photo. --}}
            <fieldset class="auto-pans" data-auto-pans hidden>
                <legend>Pans à mesurer</legend>
                <label class="check small"><input type="checkbox" data-auto-all checked> <span><strong>Toute la toiture</strong></span></label>
                <div class="auto-pan-list" data-auto-pan-list></div>
                <div data-auto-dormer-box hidden>
                    <p class="auto-pan-title small">Lucarnes et chiens-assis trouvés</p>
                    <div class="auto-pan-list" data-auto-dormer-list></div>
                </div>
                <p class="small muted auto-pan-hint">Touchez un pan ou une lucarne sur la photo pour le prendre ou le laisser. Un pan laissé laisse aussi ses lucarnes.</p>
            </fieldset>
            <label class="check small"><input type="checkbox" data-auto-roof checked> <span>Toiture : pans et longueurs</span></label>
            <label class="check small"><input type="checkbox" data-auto-walls checked> <span>Façades et pignons (portes et fenêtres à ajouter dans « Ouvertures »)</span></label>
            <label class="check small"><input type="checkbox" data-auto-replace> <span>Remplacer les surfaces, ouvertures et longueurs déjà saisies</span></label>
            <p class="alert alert-error small" data-auto-problems role="alert" hidden></p>
            <p class="small" data-auto-preview aria-live="polite"></p>
            <div class="form-actions"><button class="btn" type="button" data-auto-apply><x-icon name="check" /> Ajouter au métré</button></div>
        </div>
    </div>

    <div class="line-grid" data-aerial-hide="auto">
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
    <label class="check small" style="margin:.5rem 0"><input type="checkbox" data-aerial-keep checked> <span>Garder l'image du tracé (ou du bâtiment mesuré) avec le métré (photo du chantier, imprimée en annexe du devis)</span></label>

    <div class="form-actions">
        <button class="btn" type="button" data-aerial-apply data-aerial-only="surface"><x-icon name="check" /> Créer la surface</button>
        <button class="btn" type="button" data-aerial-apply-length data-aerial-only="length" hidden><x-icon name="check" /> Ajouter la longueur</button>
        <button class="btn btn-secondary" type="button" data-aerial-done>Terminer</button>
    </div>
    <p class="small" data-aerial-added aria-live="polite"></p>
</dialog>
