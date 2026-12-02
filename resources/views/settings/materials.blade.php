@extends('settings.layout', ['title' => 'Matériaux'])

@section('settings')
<form method="POST" action="{{ route('settings.materials') }}" class="card">
    @csrf
    @method('PUT')
    <div class="card-head"><h2>Matériaux du métré</h2></div>
    <p class="muted small">Valeurs courantes, à ajuster selon vos modèles et vos fournisseurs. « Par m² » ou « par ml » : quantité posée par mètre carré ou par mètre linéaire.
        Peintures et traitements : rendement (m² couverts par litre pour une couche) et nombre de couches par défaut. Relier un matériau à votre catalogue reprend son prix dans le devis.</p>
    @foreach (\App\Support\MaterialLibrary::CATEGORIES as $category => $categoryLabel)
        <h3 class="measure-subtitle">{{ $categoryLabel }}</h3>
        @foreach (collect($materials)->where('category', $category) as $key => $m)
            @php $p = "materials[$key]"; $base = $m['basis'] === 'length' ? 'ml' : 'm²'; @endphp
            <fieldset class="measure-row">
                <legend class="small"><label class="check"><input type="checkbox" name="{{ $p }}[enabled]" value="1" @checked($m['enabled'])> <span><strong>{{ $m['name'] }}</strong> (proposé dans le métré)</span></label></legend>
                <div class="line-grid">
                    <div class="field span-2"><label for="m-{{ $key }}-name">Nom</label><input id="m-{{ $key }}-name" type="text" name="{{ $p }}[name]" value="{{ $m['name'] }}" maxlength="120"></div>
                    @if ($m['mode'] === 'coverage')
                        <div class="field"><label for="m-{{ $key }}-coverage">Rendement ({{ $base }} par litre)</label><input id="m-{{ $key }}-coverage" type="text" inputmode="decimal" name="{{ $p }}[coverage]" value="{{ str_replace('.', ',', (string) $m['coverage']) }}"></div>
                        <div class="field"><label for="m-{{ $key }}-coats">Couches</label><input id="m-{{ $key }}-coats" type="text" inputmode="numeric" name="{{ $p }}[coats]" value="{{ $m['coats'] }}"></div>
                    @else
                        <div class="field"><label for="m-{{ $key }}-per">Quantité ({{ $m['unit'] }} par {{ $base }})</label><input id="m-{{ $key }}-per" type="text" inputmode="decimal" name="{{ $p }}[per]" value="{{ str_replace('.', ',', (string) $m['per']) }}"></div>
                    @endif
                    <div class="field"><label for="m-{{ $key }}-pack">Conditionnement ({{ $m['unit'] }}, vide = à l'unité)</label><input id="m-{{ $key }}-pack" type="text" inputmode="decimal" name="{{ $p }}[pack]" value="{{ $m['pack'] ? str_replace('.', ',', (string) $m['pack']) : '' }}"></div>
                    <div class="field"><label for="m-{{ $key }}-pack-label">Nom du conditionnement</label><input id="m-{{ $key }}-pack-label" type="text" name="{{ $p }}[pack_label]" value="{{ $m['pack_label'] }}" placeholder="ex. pot de 15 L" maxlength="40"></div>
                    <div class="field span-2"><label for="m-{{ $key }}-catalog">Prestation du catalogue (prix repris dans le devis)</label>
                        <select id="m-{{ $key }}-catalog" name="{{ $p }}[catalog_item_id]">
                            <option value="">— aucune (prix à saisir)</option>
                            @foreach ($catalog as $item)
                                <option value="{{ $item->id }}" @selected((int) $m['catalog_item_id'] === $item->id)>{{ $item->name }} ({{ \App\Support\Money::format($item->unit_price) }}{{ $item->unit ? ' / '.$item->unit : '' }})</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </fieldset>
        @endforeach
    @endforeach
    <div class="form-actions sticky-actions"><button class="btn" type="submit">Enregistrer les matériaux</button></div>
</form>
<form method="POST" action="{{ route('settings.materials.reset') }}" data-confirm="Rétablir toutes les valeurs par défaut des matériaux ?">
    @csrf
    <button class="btn btn-secondary" type="submit">Rétablir les valeurs par défaut</button>
</form>
@endsection
