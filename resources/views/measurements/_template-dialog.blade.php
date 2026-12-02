{{-- Modèle de toiture : crée les pans et les longueurs à partir des dimensions de la maison (calcul dans measure-core.js). --}}
<dialog class="sheet sheet-tall" id="roof-template-dialog" aria-labelledby="roof-template-title" data-roof-template>
    <div class="card-head">
        <h2 id="roof-template-title">Modèle de toiture</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <p class="small muted" style="margin-top:0">Dimensions de la maison mesurées au sol, murs extérieurs compris. Les pans, le faîtage, les égouts, les rives et les arêtiers sont calculés.</p>
    <fieldset class="choice-list">
        <legend>Forme du toit</legend>
        <label class="check"><input type="radio" name="tpl_kind" value="gable2" checked> <span><strong>2 pans</strong><br><span class="small muted">Faîtage au milieu, deux pignons.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="hip4"> <span><strong>4 pans (croupes)</strong><br><span class="small muted">Quatre arêtiers, pas de pignon.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="shed"> <span><strong>Appentis (1 pan)</strong><br><span class="small muted">Un seul pan, appuyé contre un mur (le mur haut n'est pas compté).</span></span></label>
    </fieldset>
    <div class="line-grid">
        <div class="field"><label for="tpl-length" data-tpl-label-length>Longueur de la maison (m)</label><input id="tpl-length" type="text" inputmode="decimal" data-tpl="length" placeholder="ex. 12"></div>
        <div class="field"><label for="tpl-width" data-tpl-label-width>Largeur de la maison (m)</label><input id="tpl-width" type="text" inputmode="decimal" data-tpl="width" placeholder="ex. 8"></div>
        <div class="field"><label for="tpl-slope">Pente ou hauteur</label><input id="tpl-slope" type="text" inputmode="decimal" data-tpl="slope" placeholder="ex. 35"></div>
        <div class="field"><label for="tpl-slope-unit">Saisie de la pente</label>
            <select id="tpl-slope-unit" data-tpl="slope_unit">
                <option value="deg">degrés (°)</option>
                <option value="pct">pour cent (%)</option>
                <option value="rise">hauteur du faîtage au-dessus des murs (m)</option>
            </select>
        </div>
        <div class="field"><label for="tpl-overhang">Débord de toit (m)</label><input id="tpl-overhang" type="text" inputmode="decimal" data-tpl="overhang" placeholder="ex. 0,30"></div>
        <div class="field"><label for="tpl-wall">Hauteur des murs (m, facultatif)</label><input id="tpl-wall" type="text" inputmode="decimal" data-tpl="wall" placeholder="pour façades et pignons"></div>
    </div>
    <label class="check small" style="margin:.5rem 0"><input type="checkbox" data-tpl="replace" checked> <span>Remplacer les surfaces, ouvertures et longueurs déjà saisies</span></label>
    <p class="alert alert-error small" data-tpl-problems role="alert" hidden></p>
    <p class="small" data-tpl-preview aria-live="polite"></p>
    <div class="form-actions"><button type="button" class="btn" data-tpl-apply><x-icon name="check" /> Créer les surfaces</button></div>
</dialog>
