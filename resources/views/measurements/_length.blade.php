@php $p = "lengths[$i]"; @endphp
<fieldset class="measure-row" data-row>
    <legend class="small"><strong data-row-number>Longueur</strong> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field"><label>Type</label>
            <select name="{{ $p }}[type]">
                @foreach (\App\Support\MaterialLibrary::LENGTH_TYPES as $key => $label)
                    <option value="{{ $key }}" @selected(($l['type'] ?? 'eaves') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label>Repère (facultatif)</label><input type="text" name="{{ $p }}[label]" value="{{ $l['label'] ?? '' }}" placeholder="ex. Façade avant" maxlength="120"></div>
        <div class="field"><label>Longueur (m)</label><input type="text" inputmode="decimal" name="{{ $p }}[length]" value="{{ $l['length'] ?? '' }}" placeholder="ex. 12,5"></div>
        <div class="field"><label>Nombre identiques</label><input type="text" inputmode="numeric" name="{{ $p }}[count]" value="{{ $l['count'] ?? '1' }}"></div>
    </div>
</fieldset>
