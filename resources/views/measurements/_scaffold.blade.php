@php $p = "scaffolds[$i]"; $id = "scaffolds-$i"; @endphp
<fieldset class="measure-row" data-row>
    <legend class="small"><strong data-row-number>Façade</strong> <button type="button" class="link-btn small" data-copy-row>Copier</button> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field span-2"><label for="{{ $id }}-label">Repère (facultatif)</label><input id="{{ $id }}-label" type="text" name="{{ $p }}[label]" value="{{ $f['label'] ?? '' }}" placeholder="ex. Façade côté rue" maxlength="120"></div>
        <div class="field"><label for="{{ $id }}-length">Longueur (m)</label><input id="{{ $id }}-length" type="text" inputmode="decimal" name="{{ $p }}[length]" value="{{ $f['length'] ?? '' }}"></div>
        <div class="field"><label for="{{ $id }}-height">Hauteur (m)</label><input id="{{ $id }}-height" type="text" inputmode="decimal" name="{{ $p }}[height]" value="{{ $f['height'] ?? '' }}"></div>
        <div class="field"><label for="{{ $id }}-count">Nombre identiques</label><input id="{{ $id }}-count" type="text" inputmode="numeric" name="{{ $p }}[count]" value="{{ $f['count'] ?? '1' }}"></div>
    </div>
</fieldset>
