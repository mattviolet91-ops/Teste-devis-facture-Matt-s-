@php $p = "openings[$i]"; $id = "openings-$i"; @endphp
<fieldset class="measure-row" data-row>
    <legend class="small"><strong data-row-number>Ouverture</strong> <button type="button" class="link-btn small" data-copy-row>Copier</button> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field"><label for="{{ $id }}-kind">Type</label>
            <select id="{{ $id }}-kind" name="{{ $p }}[kind]" data-opening-kind>
                @foreach (\App\Support\MaterialLibrary::OPENING_KINDS as $key => $label)
                    <option value="{{ $key }}" @selected(($o['kind'] ?? '') === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label for="{{ $id }}-label">Repère</label><input id="{{ $id }}-label" type="text" name="{{ $p }}[label]" value="{{ $o['label'] ?? '' }}" placeholder="ex. Fenêtre de toit, porte de garage" maxlength="120"></div>
        <div class="field"><label for="{{ $id }}-w">Largeur (m)</label><input id="{{ $id }}-w" type="text" inputmode="decimal" name="{{ $p }}[w]" value="{{ $o['w'] ?? '' }}" placeholder="ex. 0,78"></div>
        <div class="field"><label for="{{ $id }}-h"><span data-opening-h-label data-default="Hauteur (m)" data-chimney="Profondeur (m)">{{ ($o['kind'] ?? '') === 'chimney' ? 'Profondeur (m)' : 'Hauteur (m)' }}</span></label><input id="{{ $id }}-h" type="text" inputmode="decimal" name="{{ $p }}[h]" value="{{ $o['h'] ?? '' }}" placeholder="ex. 0,98"></div>
        <div class="field"><label for="{{ $id }}-count">Nombre</label><input id="{{ $id }}-count" type="text" inputmode="numeric" name="{{ $p }}[count]" value="{{ $o['count'] ?? '1' }}"></div>
        <div class="field"><label for="{{ $id }}-surface">Déduire de</label>
            <select id="{{ $id }}-surface" name="{{ $p }}[surface]" data-surface-ref data-selected="{{ $o['surface'] ?? '' }}">
                @foreach ($surfaces as $n => $s)
                    <option value="{{ $n + 1 }}" @selected((string) ($o['surface'] ?? '1') === (string) ($n + 1))>Surface {{ $n + 1 }}{{ ($s['label'] ?? '') !== '' ? ' — '.$s['label'] : '' }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <p class="small muted row-hint" data-opening-info @if (($o['kind'] ?? '') === '') hidden @endif>{{ match ($o['kind'] ?? '') {
        'roof_window' => 'Compte un raccord d\'étanchéité par fenêtre de toit.',
        'chimney' => 'Compte un abergement par cheminée, et le tour de la cheminée (largeur et profondeur) en solin.',
        'vent' => 'Compte une tuile à douille par sortie de toit (dimensions facultatives).',
        default => '',
    } }}</p>
</fieldset>
