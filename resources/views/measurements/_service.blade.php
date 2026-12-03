@php $p = "services[$i]"; $id = "services-$i"; $basis = $v['basis'] ?? 'surface:roof'; @endphp
<fieldset class="measure-row" data-row>
    <legend class="small"><strong data-row-number>Prestation</strong> <button type="button" class="link-btn small" data-copy-row>Copier</button> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field span-2"><label for="{{ $id }}-item">Prestation du catalogue</label>
            <select id="{{ $id }}-item" name="{{ $p }}[catalog_item_id]" data-service-item>
                <option value="">— choisir —</option>
                @foreach ($catalog as $item)
                    <option value="{{ $item->id }}" data-unit="{{ $item->unit }}" @selected((string) ($v['catalog_item_id'] ?? '') === (string) $item->id)>{{ $item->name }} — {{ \App\Support\Money::format($item->unit_price) }}{{ $item->unit ? ' / '.$item->unit : '' }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label for="{{ $id }}-basis">Quantité</label>
            <select id="{{ $id }}-basis" name="{{ $p }}[basis]" data-service-basis>
                @foreach (\App\Support\MaterialLibrary::serviceBases() as $key => $label)
                    <option value="{{ $key }}" @selected($basis === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field" data-only-basis="fixed"><label for="{{ $id }}-qty">Quantité saisie</label><input id="{{ $id }}-qty" type="text" inputmode="decimal" name="{{ $p }}[qty]" value="{{ $v['qty'] ?? '' }}" placeholder="ex. 1"></div>
        <div class="field"><label for="{{ $id }}-hours">Temps (heures par unité)</label><input id="{{ $id }}-hours" type="text" inputmode="decimal" name="{{ $p }}[hours]" value="{{ $v['hours'] ?? '' }}" placeholder="ex. 0,15 par m²"></div>
        <div class="field span-2"><label class="check small"><input type="checkbox" name="{{ $p }}[option]" value="1" @checked(! empty($v['option']) && $v['option'] !== '0')> <span>En option dans le devis (au choix du client, hors total)</span></label></div>
    </div>
    <p class="row-info" data-row-info aria-live="polite"></p>
</fieldset>
