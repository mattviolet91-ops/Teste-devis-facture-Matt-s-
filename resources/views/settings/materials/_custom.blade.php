{{-- Un de vos matériaux (ou le nouveau). Attend : $key (« perso_3 » ou « new »), $m (entrée de la bibliothèque, ou null), $catalog, $dec. --}}
@php
    use App\Support\LineInput;
    use App\Support\MaterialLibrary;
    $p = "custom[$key]";
    $id = "c-$key";
    $isNew = $m === null;
    $tax ??= MaterialLibrary::priceTax();
    // Nouveau matériau refusé (quantité manquante) : ce qui a été tapé revient dans le formulaire.
    $old = fn (string $field, $value) => $isNew ? old("custom.new.$field", $value) : $value;
    $rule = $old('rule', $m['rule'] ?? 'per');
@endphp
<fieldset class="measure-row custom-material" data-custom-material>
    <legend class="small">
        @if ($isNew)
            <strong>Nouveau matériau</strong>
        @else
            <label class="check"><input type="checkbox" name="{{ $p }}[enabled]" value="1" @checked($m['enabled'])> <span><strong>{{ $m['name'] }}</strong> (proposé dans le métré)</span></label>
        @endif
    </legend>
    <div class="line-grid">
        <div class="field span-2"><label for="{{ $id }}-name">Nom</label><input id="{{ $id }}-name" type="text" name="{{ $p }}[name]" value="{{ $old('name', $m['name'] ?? '') }}" maxlength="120" placeholder="{{ $isNew ? 'ex. Tuile Romane Canal, mortier, bâche…' : '' }}"></div>
        <div class="field"><label for="{{ $id }}-category">Catégorie</label>
            <select id="{{ $id }}-category" name="{{ $p }}[category]">
                @foreach (MaterialLibrary::CATEGORIES as $cat => $label)
                    <option value="{{ $cat }}" @selected($old('category', $m['category'] ?? 'divers') === $cat)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label for="{{ $id }}-rule">Calcul</label>
            <select id="{{ $id }}-rule" name="{{ $p }}[rule]" data-custom-rule>
                @foreach (MaterialLibrary::CUSTOM_RULES as $value => $label)
                    <option value="{{ $value }}" @selected($rule === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field span-2" data-rule-only="per coverage"><label for="{{ $id }}-base">Calculé sur</label>
            <select id="{{ $id }}-base" name="{{ $p }}[base]">
                @foreach (MaterialLibrary::customBases() as $value => $label)
                    <option value="{{ $value }}" @selected($old('base', $m['base'] ?? 'surface:roof') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field" data-rule-only="per"><label for="{{ $id }}-per">Quantité par m², par ml ou par pièce</label><input id="{{ $id }}-per" type="text" inputmode="decimal" name="{{ $p }}[per]" value="{{ $old('per', $rule === 'per' ? $dec($m['per'] ?? null) : '') }}" placeholder="ex. 1,1"></div>
        <div class="field" data-rule-only="fixed"><label for="{{ $id }}-fixed">Quantité par chantier</label><input id="{{ $id }}-fixed" type="text" inputmode="decimal" name="{{ $p }}[fixed]" value="{{ $old('fixed', $rule === 'fixed' ? $dec($m['per'] ?? null) : '') }}" placeholder="ex. 2"></div>
        <div class="field" data-rule-only="coverage"><label for="{{ $id }}-coverage">Rendement (m² ou ml par litre)</label><input id="{{ $id }}-coverage" type="text" inputmode="decimal" name="{{ $p }}[coverage]" value="{{ $old('coverage', $dec($m['coverage'] ?? null)) }}" placeholder="ex. 5"></div>
        <div class="field" data-rule-only="coverage"><label for="{{ $id }}-coats">Couches</label><input id="{{ $id }}-coats" type="text" inputmode="numeric" name="{{ $p }}[coats]" value="{{ $old('coats', $m['coats'] ?? '') }}" placeholder="1"></div>
        <div class="field" data-rule-only="rows"><label for="{{ $id }}-slate">Type</label>
            @php $slate = (string) $old('slate', empty($m['slate']) ? '' : '1'); @endphp
            <select id="{{ $id }}-slate" name="{{ $p }}[slate]">
                <option value="" @selected($slate === '')>Tuile</option>
                <option value="1" @selected($slate === '1')>Ardoise (un crochet par ardoise)</option>
            </select>
        </div>
        <div class="field" data-rule-only="rows"><label for="{{ $id }}-pureau">Pureau (cm)</label><input id="{{ $id }}-pureau" type="text" inputmode="decimal" name="{{ $p }}[pureau]" value="{{ $old('pureau', ($m['pureau'] ?? null) ? $dec(round($m['pureau'] * 100, 1)) : '') }}" placeholder="ex. 38"></div>
        <div class="field" data-rule-only="rows"><label for="{{ $id }}-width">Largeur utile (cm)</label><input id="{{ $id }}-width" type="text" inputmode="decimal" name="{{ $p }}[width]" value="{{ $old('width', ($m['width'] ?? null) ? $dec(round($m['width'] * 100, 1)) : '') }}" placeholder="ex. 22"></div>
        <div class="field" data-rule-only="rows"><label for="{{ $id }}-min-slope">Pente minimale (%) — notice du fabricant</label><input id="{{ $id }}-min-slope" type="text" inputmode="decimal" name="{{ $p }}[min_slope]" value="{{ $old('min_slope', $dec($m['min_slope'] ?? null)) }}" placeholder="facultatif"></div>
        <div class="field" data-rule-only="per fixed"><label for="{{ $id }}-unit">Unité</label>
            <select id="{{ $id }}-unit" name="{{ $p }}[unit]">
                @foreach (MaterialLibrary::UNITS as $value => $label)
                    <option value="{{ $value }}" @selected($old('unit', $m['unit'] ?? 'u') === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        {{-- Tuile ou ardoise : à la palette ; autres : conditionnement. --}}
        <div class="line-grid span-2 custom-pallet" data-rule-only="rows">
            @include('settings.materials._pallet', ['p' => $p, 'id' => $id, 'm' => ($m ?? []) + ['pack' => null, 'cost' => null, 'detail_cost' => null, 'slate' => false], 'dec' => $dec, 'old' => $old])
        </div>
        <div class="field" data-rule-only="per fixed coverage"><label for="{{ $id }}-pack">Conditionnement (vide = à l'unité)</label><input id="{{ $id }}-pack" type="text" inputmode="decimal" name="{{ $p }}[pack_size]" value="{{ $old('pack_size', $rule !== 'rows' ? $dec($m['pack'] ?? null) : '') }}" placeholder="ex. 25"></div>
        <div class="field" data-rule-only="per fixed coverage"><label for="{{ $id }}-pack-label">Nom du conditionnement</label><input id="{{ $id }}-pack-label" type="text" name="{{ $p }}[pack_label]" value="{{ $old('pack_label', $rule !== 'rows' ? ($m['pack_label'] ?? '') : '') }}" maxlength="40" placeholder="ex. sac de 25 kg"></div>
        <div class="field" data-rule-only="per fixed coverage"><label for="{{ $id }}-cost">Prix d'achat {{ $tax }} (€ par conditionnement, ou par unité)</label><input id="{{ $id }}-cost" type="text" inputmode="decimal" name="{{ $p }}[cost]" value="{{ $old('cost', $rule !== 'rows' && ($m['cost'] ?? null) ? LineInput::money((int) $m['cost']) : '') }}" placeholder="facultatif"></div>
        <div class="field"><label for="{{ $id }}-price">Prix de vente {{ $tax }} (€ par unité, devis)</label><input id="{{ $id }}-price" type="text" inputmode="decimal" name="{{ $p }}[price]" value="{{ $old('price', ($m['price'] ?? null) ? LineInput::money((int) $m['price']) : '') }}" placeholder="facultatif"></div>
        <div class="field span-2"><label for="{{ $id }}-catalog">Ou prestation de la bibliothèque (prix de vente dans le devis)</label>
            <select id="{{ $id }}-catalog" name="{{ $p }}[catalog_item_id]">
                <option value="">— aucune</option>
                @foreach ($catalog as $item)
                    <option value="{{ $item->id }}" @selected((int) $old('catalog_item_id', $m['catalog_item_id'] ?? 0) === $item->id)>{{ $item->name }} ({{ \App\Support\Money::format($item->unit_price) }}{{ $item->unit ? ' / '.$item->unit : '' }})</option>
                @endforeach
            </select>
        </div>
    </div>
    @unless ($isNew)
        <label class="check small" style="margin-top:.5rem"><input type="checkbox" name="{{ $p }}[delete]" value="1"> <span>Supprimer ce matériau (les métrés déjà faits le gardent)</span></label>
    @endunless
</fieldset>
