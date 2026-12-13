{{-- Tuiles et ardoises à la palette. Attend : $p (préfixe du nom), $id, $m (matériau), $dec. --}}
@php
    use App\Support\LineInput;
    $word = ! empty($m['slate']) ? 'Ardoises' : 'Tuiles';
    $pallet = (float) ($m['pack'] ?? 0) > 0;
@endphp
<div class="field"><label for="{{ $id }}-pack">{{ $word }} par palette</label><input id="{{ $id }}-pack" type="text" inputmode="decimal" name="{{ $p }}[pack]" value="{{ $pallet ? $dec($m['pack']) : '' }}" placeholder="ex. 240"></div>
<div class="field"><label for="{{ $id }}-pallet-cost">Prix de la palette HT (€)</label><input id="{{ $id }}-pallet-cost" type="text" inputmode="decimal" name="{{ $p }}[pallet_cost]" value="{{ $pallet && $m['cost'] ? LineInput::money((int) $m['cost']) : '' }}" placeholder="facultatif"></div>
<div class="field"><label for="{{ $id }}-unit-cost">Prix à l'unité HT (€, palette entamée)</label><input id="{{ $id }}-unit-cost" type="text" inputmode="decimal" name="{{ $p }}[unit_cost]" value="{{ $pallet ? ($m['detail_cost'] ? LineInput::money((int) $m['detail_cost']) : '') : ($m['cost'] ? LineInput::money((int) $m['cost']) : '') }}" placeholder="facultatif"></div>
<p class="small muted span-2" style="margin:0">Avec le prix à l'unité, le reste est compté au détail (« 6 palettes + 131 au détail »), sauf quand une palette entière revient moins cher ; sans lui, en palettes entières.</p>
