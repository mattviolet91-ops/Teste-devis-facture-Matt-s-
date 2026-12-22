{{-- Modèle de toiture : crée les pans et les longueurs à partir des dimensions de la maison (calcul dans measure-core.js). --}}
<dialog class="sheet sheet-tall" id="roof-template-dialog" aria-labelledby="roof-template-title" data-roof-template>
    <div class="card-head">
        <h2 id="roof-template-title">Modèle de toiture</h2>
        <button class="icon-btn" type="button" data-close-sheet><x-icon name="x" /><span class="visually-hidden">Fermer</span></button>
    </div>
    <p class="small muted" style="margin-top:0">Dimensions mesurées au sol, murs extérieurs compris. Les pans, le faîtage, les égouts, les rives, les arêtiers et les noues sont calculés.</p>
    <fieldset class="choice-list template-kinds">
        <legend>Forme du toit</legend>
        <label class="check"><input type="radio" name="tpl_kind" value="gable2" checked> <span><strong>2 pans</strong><br><span class="small muted">Faîtage au milieu, deux pignons.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="hip3"> <span><strong>3 pans (une croupe)</strong><br><span class="small muted">Deux long pans et une croupe : deux arêtiers, un pignon de l'autre côté.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="hip4"> <span><strong>4 pans (croupes)</strong><br><span class="small muted">Quatre arêtiers, pas de pignon.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="lshape"> <span><strong>Toit en L</strong><br><span class="small muted">Corps principal à 2 pans et une aile, avec deux noues.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="mansard"> <span><strong>Mansarde</strong><br><span class="small muted">Brisis raide en bas, terrasson en haut, de chaque côté.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="shed"> <span><strong>Appentis ou auvent (1 pan)</strong><br><span class="small muted">Un seul pan, appuyé contre un mur (le mur haut n'est pas compté).</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="dormer"> <span><strong>Lucarne ou chien-assis (ajoutée)</strong><br><span class="small muted">À 2 pans, à croupe, rampante ou chien-assis : toit, jouées, façade, noues et solins, ajoutés aux surfaces déjà saisies.</span></span></label>
        <label class="check"><input type="radio" name="tpl_kind" value="tower"> <span><strong>Tour ronde (ajoutée)</strong><br><span class="small muted">Toit en cône : sa surface exacte, l'égout rond, l'épi du sommet et le mur rond ; tour entière ou engagée dans la maison, ajoutée aux surfaces déjà saisies.</span></span></label>
    </fieldset>
    <div class="line-grid">
        <div class="field"><label for="tpl-length" data-tpl-label-length>Longueur de la maison (m)</label><input id="tpl-length" type="text" inputmode="decimal" data-tpl="length" placeholder="ex. 12"></div>
        <div class="field" data-tpl-hide="tower"><label for="tpl-width" data-tpl-label-width>Largeur de la maison (m)</label><input id="tpl-width" type="text" inputmode="decimal" data-tpl="width" placeholder="ex. 8"></div>
        <div class="field" data-tpl-only="lshape"><label for="tpl-wing-length">Avancée de l'aile depuis le mur (m)</label><input id="tpl-wing-length" type="text" inputmode="decimal" data-tpl="wingLength" placeholder="ex. 5"></div>
        <div class="field" data-tpl-only="lshape"><label for="tpl-wing-width">Largeur de l'aile (m)</label><input id="tpl-wing-width" type="text" inputmode="decimal" data-tpl="wingWidth" placeholder="ex. 6"></div>
        <div class="field"><label for="tpl-slope" data-tpl-label-slope>Pente ou hauteur</label><input id="tpl-slope" type="text" inputmode="decimal" data-tpl="slope" placeholder="ex. 35">
            <button type="button" class="link-btn small slope-measure" data-slope-measure='[data-tpl="slope"]' data-slope-unit='[data-tpl="slope_unit"]' hidden><x-icon name="crosshair" /> Mesurer avec le téléphone</button></div>
        <div class="field"><label for="tpl-slope-unit">Saisie de la pente</label>
            <select id="tpl-slope-unit" data-tpl="slope_unit">
                <option value="deg">degrés (°)</option>
                <option value="pct">pour cent (%)</option>
                <option value="rise">hauteur du faîtage au-dessus des murs (m)</option>
            </select>
        </div>
        <div class="field" data-tpl-only="mansard"><label for="tpl-brisis-slope">Pente du brisis (°)</label><input id="tpl-brisis-slope" type="text" inputmode="decimal" data-tpl="brisisSlope" placeholder="ex. 70"></div>
        <div class="field" data-tpl-only="mansard"><label for="tpl-brisis-height">Hauteur du brisis (m)</label><input id="tpl-brisis-height" type="text" inputmode="decimal" data-tpl="brisisHeight" placeholder="ex. 2,5"></div>
        <div class="field" data-tpl-only="dormer"><label for="tpl-dormer-type">Sorte de lucarne</label>
            <select id="tpl-dormer-type" data-tpl="dormerType">
                <option value="gable">À 2 pans (jacobine)</option>
                <option value="hip">À croupe (capucine)</option>
                <option value="shed">Rampante (1 pan, dans le sens du toit)</option>
                <option value="reverse">Chien-assis (1 pan, pente inversée)</option>
            </select>
        </div>
        <div class="field" data-tpl-only="dormer"><label for="tpl-dormer-side">Sur le pan (pour la 3D)</label>
            <select id="tpl-dormer-side" data-tpl="dormerSide">
                <option value="front">Avant</option>
                <option value="back">Arrière</option>
            </select>
        </div>
        <div class="field" data-tpl-only="tower"><label for="tpl-tower-part">Tour</label>
            <select id="tpl-tower-part" data-tpl="towerPart">
                <option value="1">Entière</option>
                <option value="0.75">Aux ¾ (dans un angle)</option>
                <option value="0.5">À moitié (contre la façade)</option>
            </select>
        </div>
        <div class="field" data-tpl-only="dormer"><label for="tpl-front-height">Hauteur de la façade de lucarne (m)</label><input id="tpl-front-height" type="text" inputmode="decimal" data-tpl="frontHeight" placeholder="ex. 1,2"></div>
        <div class="field" data-tpl-only="dormer"><label for="tpl-count">Nombre de lucarnes identiques</label><input id="tpl-count" type="text" inputmode="numeric" data-tpl="count" value="1"></div>
        <div class="field" data-tpl-hide="dormer"><label for="tpl-overhang">Débord de toit (m)</label><input id="tpl-overhang" type="text" inputmode="decimal" data-tpl="overhang" placeholder="ex. 0,30"></div>
        <div class="field" data-tpl-hide="dormer"><label for="tpl-wall">Hauteur des murs (m, facultatif)</label><input id="tpl-wall" type="text" inputmode="decimal" data-tpl="wall" placeholder="pour façades et pignons"></div>
    </div>
    @include('measurements._dormer-diagrams')
    <p class="small muted" data-tpl-only="dormer">L : largeur de la façade de la lucarne. H : hauteur de sa façade, du toit à son égout (ou au bord de son toit). P : profondeur au sol, de sa façade jusqu'où elle rejoint le toit. Noues, solins des jouées et raccords sont comptés ; le toit principal sous la lucarne est retiré du premier pan de toit (ouverture « Sous les lucarnes »).</p>
    <p class="small muted" data-tpl-only="tower">Diamètre au nu du mur. Toit en cône : ardoises ou tuiles à tailler, prévoyez plus de chutes. L'épi du sommet est compté avec les « Rencontres d'arêtiers » ; tour engagée : ses deux raccords contre la maison et deux fonds de gouttière en plus.</p>
    <label class="check small" style="margin:.5rem 0"><input type="checkbox" data-tpl="replace" checked> <span>Remplacer les surfaces, ouvertures et longueurs déjà saisies</span></label>
    <p class="alert alert-error small" data-tpl-problems role="alert" hidden></p>
    <p class="small" data-tpl-preview aria-live="polite"></p>
    <div class="form-actions"><button type="button" class="btn" data-tpl-apply><x-icon name="check" /> Créer les surfaces</button></div>
</dialog>
