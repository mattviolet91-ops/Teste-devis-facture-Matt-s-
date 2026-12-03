@php $p = "lengths[$i]"; $id = "lengths-$i"; @endphp
<fieldset class="measure-row" data-row>
    <legend class="small"><strong data-row-number>Longueur</strong> <button type="button" class="link-btn small" data-copy-row>Copier</button> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field"><label for="{{ $id }}-type">Type</label>
            <select id="{{ $id }}-type" name="{{ $p }}[type]">
                @foreach (\App\Support\MaterialLibrary::LENGTH_TYPES as $key => $label)
                    <option value="{{ $key }}" @selected(($l['type'] ?? 'eaves') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label for="{{ $id }}-label">Repère (facultatif)</label><input id="{{ $id }}-label" type="text" name="{{ $p }}[label]" value="{{ $l['label'] ?? '' }}" placeholder="ex. Façade avant" maxlength="120"></div>
        <div class="field"><label for="{{ $id }}-length">Longueur (m)</label><input id="{{ $id }}-length" type="text" inputmode="decimal" name="{{ $p }}[length]" value="{{ $l['length'] ?? '' }}" placeholder="ex. 12,5"></div>
        <div class="field"><label for="{{ $id }}-count">Nombre identiques</label><input id="{{ $id }}-count" type="text" inputmode="numeric" name="{{ $p }}[count]" value="{{ $l['count'] ?? '1' }}"></div>
    </div>
</fieldset>
