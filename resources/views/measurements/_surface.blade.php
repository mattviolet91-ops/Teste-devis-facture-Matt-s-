@php $p = "surfaces[$i]"; $id = "surfaces-$i"; $shape = $s['shape'] ?? 'rect'; $type = $s['type'] ?? 'roof'; $unit = $s['slope_unit'] ?? 'deg'; @endphp
<fieldset class="measure-row" data-row data-shape="{{ $shape }}" data-type="{{ $type }}">
    <legend class="small"><strong data-row-number>Surface</strong> <button type="button" class="link-btn small" data-copy-row>Copier</button> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="measure-row-body">
        <div class="line-grid">
            <div class="field"><label for="{{ $id }}-type">Type</label>
                <select id="{{ $id }}-type" name="{{ $p }}[type]" data-surface-type>
                    @foreach (\App\Support\MaterialLibrary::SURFACE_TYPES as $key => $label)
                        <option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field"><label for="{{ $id }}-shape">Forme</label>
                <select id="{{ $id }}-shape" name="{{ $p }}[shape]" data-surface-shape>
                    @foreach (['rect' => 'Rectangle', 'trapeze' => 'Trapèze', 'triangle' => 'Triangle (croupe)', 'gable' => 'Pignon (mur + pointe)'] as $key => $label)
                        <option value="{{ $key }}" @selected($shape === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field span-2"><label for="{{ $id }}-label">Repère (facultatif)</label><input id="{{ $id }}-label" type="text" name="{{ $p }}[label]" value="{{ $s['label'] ?? '' }}" placeholder="ex. Pan nord, pignon côté rue" maxlength="120"></div>
            <div class="field"><label for="{{ $id }}-a"><span class="dim" aria-hidden="true">A</span> <span data-label-a data-rect="Longueur (m)" data-trapeze="Grande base (m)" data-triangle="Base (m)" data-gable="Largeur (m)">Longueur (m)</span></label><input id="{{ $id }}-a" type="text" inputmode="decimal" name="{{ $p }}[a]" value="{{ $s['a'] ?? '' }}" placeholder="ex. 12,5"></div>
            <div class="field" data-only="trapeze"><label for="{{ $id }}-b"><span class="dim" aria-hidden="true">B</span> Petite base (m)</label><input id="{{ $id }}-b" type="text" inputmode="decimal" name="{{ $p }}[b]" value="{{ $s['b'] ?? '' }}"></div>
            <div class="field"><label for="{{ $id }}-h"><span class="dim" aria-hidden="true">H</span> <span data-label-h data-rect="Largeur (m)" data-trapeze="Hauteur (m)" data-triangle="Hauteur (m)" data-gable="Hauteur à l'égout (m)">Largeur (m)</span></label><input id="{{ $id }}-h" type="text" inputmode="decimal" name="{{ $p }}[h]" value="{{ $s['h'] ?? '' }}" placeholder="ex. 6"></div>
            <div class="field" data-only="gable"><label for="{{ $id }}-h2"><span class="dim" aria-hidden="true">H2</span> Hauteur au faîtage (m)</label><input id="{{ $id }}-h2" type="text" inputmode="decimal" name="{{ $p }}[h2]" value="{{ $s['h2'] ?? '' }}"></div>
            <div class="field" data-only-type="roof"><label for="{{ $id }}-slope">Pente ou hauteur</label><input id="{{ $id }}-slope" type="text" inputmode="decimal" name="{{ $p }}[slope]" value="{{ $s['slope'] ?? '' }}" placeholder="vide = rampant">
                <button type="button" class="link-btn small slope-measure" data-slope-measure='[name$="[slope]"]' data-slope-unit='[name$="[slope_unit]"]' hidden><x-icon name="crosshair" /> Mesurer avec le téléphone</button></div>
            <div class="field" data-only-type="roof"><label for="{{ $id }}-slope-unit">Saisie de la pente</label>
                <select id="{{ $id }}-slope-unit" name="{{ $p }}[slope_unit]">
                    <option value="deg" @selected(! in_array($unit, ['pct', 'rise'], true))>degrés (°)</option>
                    <option value="pct" @selected($unit === 'pct')>pour cent (%)</option>
                    <option value="rise" @selected($unit === 'rise')>hauteur du pan (m)</option>
                </select>
            </div>
            <div class="field"><label for="{{ $id }}-count">Nombre identiques</label><input id="{{ $id }}-count" type="text" inputmode="numeric" name="{{ $p }}[count]" value="{{ $s['count'] ?? '1' }}"></div>
        </div>
        @include('measurements._diagrams')
    </div>
    <p class="small muted" data-only-type="roof" style="margin:.25rem 0 0">Pan mesuré au sol (vu de dessus) : indiquez la pente, ou la hauteur entre le bas et le haut du pan. Mesuré directement sur le rampant : laissez vide.</p>
    <p class="row-info" data-row-info aria-live="polite"></p>
</fieldset>
