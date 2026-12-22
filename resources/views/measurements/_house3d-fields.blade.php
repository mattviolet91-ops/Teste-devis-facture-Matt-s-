{{-- Dimensions de la maison pour la 3D (fenêtre du métré, simulation de couleur en 3D). --}}
@php $kinds = ['gable2' => '2 pans', 'hip3' => '3 pans (une croupe)', 'hip4' => '4 pans (croupes)', 'lshape' => 'Toit en L', 'mansard' => 'Mansarde', 'shed' => 'Appentis (1 pan)', 'flat' => 'Toit plat']; @endphp
<div class="line-grid">
    <div class="field"><label for="h3d-kind">Forme du toit</label>
        <select id="h3d-kind" data-h3d="kind">
            @foreach ($kinds as $key => $label)
                <option value="{{ $key }}">{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field"><label for="h3d-length">Longueur (m)</label><input id="h3d-length" type="text" inputmode="decimal" data-h3d="length" placeholder="ex. 12"></div>
    <div class="field"><label for="h3d-width">Largeur (m)</label><input id="h3d-width" type="text" inputmode="decimal" data-h3d="width" placeholder="ex. 8"></div>
    <div class="field"><label for="h3d-wall">Hauteur des murs (m)</label><input id="h3d-wall" type="text" inputmode="decimal" data-h3d="wallHeight" placeholder="ex. 3"></div>
    <div class="field" data-h3d-hide="flat"><label for="h3d-slope">Pente</label><input id="h3d-slope" type="text" inputmode="decimal" data-h3d="slope" placeholder="ex. 35"></div>
    <div class="field" data-h3d-hide="flat"><label for="h3d-unit">Pente en</label>
        <select id="h3d-unit" data-h3d="slopeUnit">
            <option value="deg">degrés (°)</option>
            <option value="pct">pour cent (%)</option>
            <option value="rise">hauteur du faîtage au-dessus des murs (m)</option>
        </select>
    </div>
    <div class="field" data-h3d-hide="flat"><label for="h3d-overhang">Débord de toit (m)</label><input id="h3d-overhang" type="text" inputmode="decimal" data-h3d="overhang" placeholder="ex. 0,30"></div>
    <div class="field" data-h3d-only="lshape"><label for="h3d-wing-length">Avancée de l'aile (m)</label><input id="h3d-wing-length" type="text" inputmode="decimal" data-h3d="wingLength" placeholder="ex. 5"></div>
    <div class="field" data-h3d-only="lshape"><label for="h3d-wing-width">Largeur de l'aile (m)</label><input id="h3d-wing-width" type="text" inputmode="decimal" data-h3d="wingWidth" placeholder="ex. 6"></div>
    <div class="field" data-h3d-only="mansard"><label for="h3d-brisis-slope">Pente du brisis (°)</label><input id="h3d-brisis-slope" type="text" inputmode="decimal" data-h3d="brisisSlope" placeholder="ex. 70"></div>
    <div class="field" data-h3d-only="mansard"><label for="h3d-brisis-height">Hauteur du brisis (m)</label><input id="h3d-brisis-height" type="text" inputmode="decimal" data-h3d="brisisHeight" placeholder="ex. 2,5"></div>
</div>
{{-- Lucarnes : jusqu'à 4 groupes (sorte, pan, nombre, dimensions), ajoutés ou retirés par house3d.js (dormerFields). --}}
<fieldset class="h3d-dormers" data-h3d-dormers data-h3d-hide="flat">
    <legend>Lucarnes</legend>
    <p class="small muted" data-h3d-dormer-none>Aucune lucarne.</p>
    <div data-h3d-dormer-list></div>
    <button type="button" class="btn btn-secondary btn-sm" data-h3d-dormer-add><x-icon name="plus" /> Ajouter des lucarnes</button>
    <template data-h3d-dormer-template>
        <div class="h3d-dormer" data-h3d-dormer>
            <div class="line-grid">
                <div class="field span-2"><label>Sorte</label>
                    <select data-h3d-dormer-field="type">
                        <option value="gable">À 2 pans (jacobine)</option>
                        <option value="hip">À croupe (capucine)</option>
                        <option value="shed">Rampante (1 pan)</option>
                        <option value="reverse">Chien-assis (pente inversée)</option>
                    </select>
                </div>
                <div class="field"><label>Pan</label>
                    <select data-h3d-dormer-field="side">
                        <option value="front">Avant</option>
                        <option value="back">Arrière</option>
                    </select>
                </div>
                <div class="field"><label>Nombre</label><input type="text" inputmode="numeric" data-h3d-dormer-field="count"></div>
                <div class="field"><label>Largeur (m)</label><input type="text" inputmode="decimal" data-h3d-dormer-field="width" placeholder="ex. 1,2"></div>
                <div class="field"><label>Hauteur de façade (m)</label><input type="text" inputmode="decimal" data-h3d-dormer-field="frontHeight" placeholder="ex. 1,2"></div>
                <div class="field"><label>Pente de son toit (°)</label><input type="text" inputmode="decimal" data-h3d-dormer-field="slope" placeholder="ex. 40"></div>
            </div>
            <button type="button" class="link-btn small" data-h3d-dormer-remove><x-icon name="trash" /> Retirer ces lucarnes</button>
        </div>
    </template>
</fieldset>
