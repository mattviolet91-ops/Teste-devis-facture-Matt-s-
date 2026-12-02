@php $p = "surfaces[$i]"; $shape = $s['shape'] ?? 'rect'; $type = $s['type'] ?? 'roof'; @endphp
<fieldset class="measure-row" data-row data-shape="{{ $shape }}" data-type="{{ $type }}">
    <legend class="small"><strong data-row-number>Surface</strong> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field"><label>Type</label>
            <select name="{{ $p }}[type]" data-surface-type>
                @foreach (\App\Support\MaterialLibrary::SURFACE_TYPES as $key => $label)
                    <option value="{{ $key }}" @selected($type === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label>Forme</label>
            <select name="{{ $p }}[shape]" data-surface-shape>
                @foreach (['rect' => 'Rectangle', 'trapeze' => 'Trapèze', 'triangle' => 'Triangle (croupe)', 'gable' => 'Pignon (mur + pointe)'] as $key => $label)
                    <option value="{{ $key }}" @selected($shape === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field span-2"><label>Repère (facultatif)</label><input type="text" name="{{ $p }}[label]" value="{{ $s['label'] ?? '' }}" placeholder="ex. Pan nord, pignon côté rue" maxlength="120"></div>
        <div class="field"><label data-label-a data-rect="Longueur (m)" data-trapeze="Grande base (m)" data-triangle="Base (m)" data-gable="Largeur (m)">Longueur (m)</label><input type="text" inputmode="decimal" name="{{ $p }}[a]" value="{{ $s['a'] ?? '' }}" placeholder="ex. 12,5"></div>
        <div class="field" data-only="trapeze"><label>Petite base (m)</label><input type="text" inputmode="decimal" name="{{ $p }}[b]" value="{{ $s['b'] ?? '' }}"></div>
        <div class="field"><label data-label-h data-rect="Largeur / rampant (m)" data-trapeze="Hauteur (m)" data-triangle="Hauteur (m)" data-gable="Hauteur à l'égout (m)">Largeur / rampant (m)</label><input type="text" inputmode="decimal" name="{{ $p }}[h]" value="{{ $s['h'] ?? '' }}" placeholder="ex. 6"></div>
        <div class="field" data-only="gable"><label>Hauteur au faîtage (m)</label><input type="text" inputmode="decimal" name="{{ $p }}[h2]" value="{{ $s['h2'] ?? '' }}"></div>
        <div class="field" data-only-type="roof"><label>Pente (mesure au sol)</label><input type="text" inputmode="decimal" name="{{ $p }}[slope]" value="{{ $s['slope'] ?? '' }}" placeholder="vide = rampant"></div>
        <div class="field" data-only-type="roof"><label>Unité de pente</label>
            <select name="{{ $p }}[slope_unit]">
                <option value="deg" @selected(($s['slope_unit'] ?? 'deg') !== 'pct')>degrés (°)</option>
                <option value="pct" @selected(($s['slope_unit'] ?? '') === 'pct')>pour cent (%)</option>
            </select>
        </div>
        <div class="field"><label>Nombre identiques</label><input type="text" inputmode="numeric" name="{{ $p }}[count]" value="{{ $s['count'] ?? '1' }}"></div>
    </div>
</fieldset>
