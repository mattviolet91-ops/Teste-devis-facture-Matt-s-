{{-- Matériau ajouté au métré (pas dans la liste). Attend : $i, $x ; $showCosts (gérant : prix d'achat, « Garder »). --}}
@php $p = "extras[$i]"; $id = "extras-$i"; $showCosts = $showCosts ?? false; $tax ??= \App\Support\MaterialLibrary::priceTax(); @endphp
<fieldset class="measure-row" data-row>
    <legend class="small"><strong data-row-number>Matériau</strong> <button type="button" class="link-btn small" data-copy-row>Copier</button> <button type="button" class="link-btn small" data-remove-row>Retirer</button></legend>
    <div class="line-grid">
        <div class="field span-2"><label for="{{ $id }}-name">Nom</label><input id="{{ $id }}-name" type="text" name="{{ $p }}[name]" value="{{ $x['name'] ?? '' }}" maxlength="120" placeholder="ex. Mortier de scellement"></div>
        <div class="field"><label for="{{ $id }}-qty">Quantité</label><input id="{{ $id }}-qty" type="text" inputmode="decimal" name="{{ $p }}[qty]" value="{{ $x['qty'] ?? '' }}"></div>
        <div class="field"><label for="{{ $id }}-unit">Unité</label>
            <select id="{{ $id }}-unit" name="{{ $p }}[unit]">
                @foreach (\App\Support\MaterialLibrary::UNITS as $unit => $label)
                    <option value="{{ $unit }}" @selected(($x['unit'] ?? 'u') === $unit)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @if ($showCosts)
            <div class="field"><label for="{{ $id }}-cost">Prix d'achat {{ $tax }} (€ par unité)</label><input id="{{ $id }}-cost" type="text" inputmode="decimal" name="{{ $p }}[cost]" value="{{ $x['cost'] ?? '' }}" placeholder="facultatif"></div>
        @endif
        <div class="field"><label for="{{ $id }}-price">Prix de vente {{ $tax }} (€ par unité)</label><input id="{{ $id }}-price" type="text" inputmode="decimal" name="{{ $p }}[price]" value="{{ $x['price'] ?? '' }}" placeholder="facultatif, pour le devis"></div>
    </div>
    <div class="extra-checks">
        <label class="check small"><input type="checkbox" name="{{ $p }}[option]" value="1" @checked(! empty($x['option']))> <span>En option</span></label>
        @if ($showCosts)
            <label class="check small"><input type="checkbox" name="{{ $p }}[keep]" value="1" @checked(! empty($x['keep']))> <span>Garder dans mes matériaux (pour les prochains métrés)</span></label>
        @endif
    </div>
</fieldset>
