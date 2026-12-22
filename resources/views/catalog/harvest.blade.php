@extends('layouts.app', ['title' => 'Ajouter depuis mes devis'])

@php
    use App\Support\Money;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;

    $taken = array_map('strval', (array) old('take', []));
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Ajouter depuis mes devis</h1>
            <p>Les prestations de vos devis qui ne sont pas encore dans la bibliothèque, une seule fois même si elles sont écrites de plusieurs façons. Cochez celles à ajouter : vous pouvez alors changer leur nom, leur description, leur catégorie et leur TVA avant de les enregistrer. Le prix proposé est celui que vous mettez le plus souvent. Vos devis ne sont pas modifiés.</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('catalog.index') }}"><x-icon name="chevron-left" /> Prestations</a>
    </div>

    <div class="card">
        <p style="margin:0">Lus : <strong>{{ $quotes }}</strong> devis de l'application{{ $wix_total ? ',' : '.' }}
            @if ($wix_total) <strong>{{ $wix_read }}</strong> ancien{{ $wix_read > 1 ? 's' : '' }} devis Wix sur {{ $wix_total }}.@endif
        </p>
        @if ($wix_read < $wix_total)
            <p class="small muted">Les PDF des anciens devis Wix se lisent un peu à la fois : chaque passage lit la suite, ceux déjà lus sont gardés.</p>
            <p style="margin-bottom:0"><a class="btn btn-secondary btn-sm" href="{{ route('catalog.harvest') }}"><x-icon name="refresh" /> Lire la suite des devis Wix</a></p>
        @endif
    </div>

    @if (! count($suggestions))
        <div class="card empty"><x-icon name="book" /><h2>Rien de nouveau à ajouter</h2>
            <p class="muted">Toutes les prestations de vos devis lus sont déjà dans la bibliothèque{{ count($dismissed) ? ' ou retirées de la liste' : '' }}.</p></div>
    @else
        <form method="POST" action="{{ route('catalog.harvest.store') }}" id="harvest" data-only-changed>
            @csrf
            {{-- Touche Entrée dans un champ : ajoute (et ne retire pas la première prestation de la liste). --}}
            <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Ajouter les prestations cochées</button>
            <div class="btn-row" style="margin:0 0 .75rem">
                <button type="button" class="btn btn-secondary btn-sm" data-check-all="#harvest">Tout cocher</button>
                <button type="button" class="btn btn-secondary btn-sm" data-check-none="#harvest">Tout décocher</button>
                <span class="muted small" style="align-self:center">{{ count($suggestions) }} prestation{{ count($suggestions) > 1 ? 's' : '' }} trouvée{{ count($suggestions) > 1 ? 's' : '' }}, de la plus fréquente à la moins fréquente.</span>
            </div>
            @error('take')<p class="field"><span class="error" role="alert">{{ $message }}</span></p>@enderror
            <ul class="list harvest-list">
                @foreach ($suggestions as $i => $s)
                    @php
                        $k = $s['key'];
                        $p = 'items['.$k.']';
                        $o = 'items.'.$k;
                        $on = in_array($k, $taken, true);
                        $vat = $s['vat_rate'] === null ? '' : (string) $s['vat_rate'];
                        $vatOptions = $vatRates->all();
                        if ($vat !== '' && ! isset($vatOptions[(int) $vat])) {
                            $vatOptions[(int) $vat] = str_replace('.', ',', rtrim(rtrim(number_format((int) $vat / 100, 2, '.', ''), '0'), '.')).' %';
                        }
                    @endphp
                    <li class="card harvest-item">
                        <label class="check">
                            <input type="checkbox" name="take[]" value="{{ $k }}" data-reveal="harvest-edit-{{ $i }}" @checked($on)>
                            <span>
                                <strong>{{ $s['name'] }}</strong>
                                <span class="amount">{{ $s['unit_price'] ? Money::format($s['unit_price']) : 'Prix à saisir' }}</span> <span class="muted small">/ {{ $units[$s['unit']] ?? $s['unit'] }}</span>
                                @if ($s['min_price'] !== $s['max_price'])<span class="muted small"> · de {{ Money::format($s['min_price']) }} à {{ Money::format($s['max_price']) }}</span>@endif
                                <br><span class="muted small">Dans {{ $s['count'] }} devis{{ $s['from_wix'] && $s['from_app'] ? ' (dont '.$s['from_wix'].' Wix)' : ($s['from_wix'] ? ' Wix' : '') }}@if ($s['last']) · dernier le {{ Carbon::parse($s['last'])->format('d/m/Y') }}@endif · {{ implode(', ', $s['documents']) }}{{ $s['count'] > count($s['documents']) ? '…' : '' }}</span>
                                @if ($s['variants'])<br><span class="muted small">Aussi écrit : « {!! implode(' », « ', array_map('e', $s['variants'])) !!} »</span>@endif
                            </span>
                        </label>
                        @if ($s['description'] !== '')
                            <details class="small harvest-preview">
                                <summary>Description</summary>
                                <p class="muted" style="white-space:pre-line;margin:.25rem 0 0">{{ Str::limit($s['description'], 1200) }}</p>
                            </details>
                        @endif
                        <fieldset class="harvest-edit" id="harvest-edit-{{ $i }}" @if (! $on) hidden disabled @endif>
                            <legend class="visually-hidden">Modifier « {{ $s['name'] }} » avant de l'enregistrer</legend>
                            <div class="form-grid cols-2">
                                <div class="field span-2 @error($o.'.name') has-error @enderror">
                                    <label for="harvest-{{ $i }}-name">Nom</label>
                                    <input type="text" id="harvest-{{ $i }}-name" name="{{ $p }}[name]" value="{{ old($o.'.name', $s['name']) }}" data-default="{{ $s['name'] }}" maxlength="200" required>
                                    @error($o.'.name')<span class="error">{{ $message }}</span>@enderror
                                </div>
                                <div class="field span-2 @error($o.'.description') has-error @enderror">
                                    <label for="harvest-{{ $i }}-description">Description (une étape par ligne)</label>
                                    <textarea id="harvest-{{ $i }}-description" name="{{ $p }}[description]" rows="4" maxlength="5000" data-default="{{ $s['description'] }}">{{ old($o.'.description', $s['description']) }}</textarea>
                                    @error($o.'.description')<span class="error">{{ $message }}</span>@enderror
                                </div>
                                <div class="field">
                                    <label for="harvest-{{ $i }}-category">Catégorie</label>
                                    <select id="harvest-{{ $i }}-category" name="{{ $p }}[category_id]" data-default="{{ $s['category_id'] }}">
                                        <option value="">Sans catégorie</option>
                                        @foreach ($categories as $id => $name)
                                            <option value="{{ $id }}" @selected((string) old($o.'.category_id', (string) $s['category_id']) === (string) $id)>{{ $name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="harvest-{{ $i }}-vat">TVA</label>
                                    <select id="harvest-{{ $i }}-vat" name="{{ $p }}[vat_rate]" data-default="{{ $vat }}">
                                        <option value="">Taux par défaut</option>
                                        @foreach ($vatOptions as $rate => $label)
                                            <option value="{{ $rate }}" @selected((string) old($o.'.vat_rate', $vat) === (string) $rate)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <p class="muted small" style="margin:.5rem 0 0">Le prix et l'unité restent ceux proposés : ils se changent ensuite dans la bibliothèque.</p>
                        </fieldset>
                        <div class="btn-row harvest-actions">
                            <button type="submit" class="btn btn-secondary btn-sm" formaction="{{ route('catalog.harvest.dismiss') }}" formnovalidate name="dismiss" value="{{ $k }}"><x-icon name="x" /> Retirer de la liste</button>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="form-actions sticky-actions">
                <button class="btn" type="submit"><x-icon name="plus" /> <span>Ajouter les prestations cochées (<span data-check-count>0</span>)</span></button>
            </div>
        </form>
    @endif

    @if (count($dismissed))
        <details class="card fold" id="retirees" data-fold>
            <summary class="card-head">
                <h2><x-icon name="eye" class="card-title-icon" /> Voir les prestations retirées</h2>
                <span class="badge">{{ count($dismissed) }} <x-icon name="chevron-down" class="fold-chevron" /></span>
            </summary>
            <p class="muted small" style="margin-top:0">Elles ne sont plus proposées. « Remettre dans la liste » la propose de nouveau.</p>
            <ul class="list harvest-dismissed">
                @foreach ($dismissed as $s)
                    <li>
                        <span><strong>{{ $s['name'] }}</strong> <span class="muted small">· dans {{ $s['count'] }} devis</span></span>
                        <form method="POST" action="{{ route('catalog.harvest.restore') }}">
                            @csrf
                            <input type="hidden" name="restore" value="{{ $s['key'] }}">
                            <button class="btn btn-secondary btn-sm" type="submit"><x-icon name="undo" /> Remettre dans la liste</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </details>
    @endif

    @if (count($near))
        <details class="card fold" id="deja" data-fold>
            <summary class="card-head">
                <h2><x-icon name="book" class="card-title-icon" /> Déjà dans la bibliothèque sous un autre nom</h2>
                <span class="badge">{{ count($near) }} <x-icon name="chevron-down" class="fold-chevron" /></span>
            </summary>
            <p class="muted small" style="margin-top:0">Pas proposées : la bibliothèque a déjà la même prestation, écrite un peu autrement.</p>
            <ul class="list harvest-near">
                @foreach ($near as $n)
                    <li>« {{ $n['name'] }} » <span class="muted small">(dans {{ $n['count'] }} devis) → déjà : « {{ $n['library'] }} »</span></li>
                @endforeach
            </ul>
        </details>
    @endif
@endsection
