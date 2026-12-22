@extends('layouts.app', ['title' => 'Ajouter depuis mes devis'])

@php
    use App\Support\Money;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Str;
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Ajouter depuis mes devis</h1>
            <p>Les prestations de vos devis qui ne sont pas encore dans la bibliothèque. Cochez celles à ajouter : le prix proposé est celui que vous mettez le plus souvent, l'unité la plus fréquente et la description la plus récente (tout se modifie ensuite dans la bibliothèque). Vos devis ne sont pas modifiés.</p>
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
            <p class="muted">Toutes les prestations de vos devis lus sont déjà dans la bibliothèque.</p></div>
    @else
        <form method="POST" action="{{ route('catalog.harvest.store') }}" id="harvest">
            @csrf
            <div class="btn-row" style="margin:0 0 .75rem">
                <button type="button" class="btn btn-secondary btn-sm" data-check-all="#harvest">Tout cocher</button>
                <button type="button" class="btn btn-secondary btn-sm" data-check-none="#harvest">Tout décocher</button>
                <span class="muted small" style="align-self:center">{{ count($suggestions) }} prestation{{ count($suggestions) > 1 ? 's' : '' }} trouvée{{ count($suggestions) > 1 ? 's' : '' }}, de la plus fréquente à la moins fréquente.</span>
            </div>
            @error('take')<p class="field"><span class="error" role="alert">{{ $message }}</span></p>@enderror
            <ul class="list harvest-list">
                @foreach ($suggestions as $i => $s)
                    <li class="card harvest-item">
                        <label class="check">
                            <input type="checkbox" name="take[]" value="{{ $s['key'] }}" @checked(in_array($s['key'], (array) old('take', []), true))>
                            <span>
                                <strong>{{ $s['name'] }}</strong>
                                <span class="amount">{{ $s['unit_price'] ? Money::format($s['unit_price']) : 'Prix à saisir' }}</span> <span class="muted small">/ {{ $units[$s['unit']] ?? $s['unit'] }}</span>
                                @if ($s['min_price'] !== $s['max_price'])<span class="muted small"> · de {{ Money::format($s['min_price']) }} à {{ Money::format($s['max_price']) }}</span>@endif
                                <br><span class="muted small">Dans {{ $s['count'] }} devis{{ $s['from_wix'] && $s['from_app'] ? ' (dont '.$s['from_wix'].' Wix)' : ($s['from_wix'] ? ' Wix' : '') }}@if ($s['last']) · dernier le {{ Carbon::parse($s['last'])->format('d/m/Y') }}@endif · {{ implode(', ', $s['documents']) }}{{ $s['count'] > count($s['documents']) ? '…' : '' }}</span>
                            </span>
                        </label>
                        @if ($s['description'] !== '')
                            <details class="small">
                                <summary>Description</summary>
                                <p class="muted" style="white-space:pre-line;margin:.25rem 0 0">{{ Str::limit($s['description'], 1200) }}</p>
                            </details>
                        @endif
                        <div class="field" style="margin-top:.5rem">
                            <label for="category-{{ $i }}">Catégorie</label>
                            <select id="category-{{ $i }}" name="category[{{ $s['key'] }}]">
                                <option value="">Sans catégorie</option>
                                @foreach ($categories as $id => $name)
                                    <option value="{{ $id }}" @selected((string) old('category.'.$s['key'], (string) $s['category_id']) === (string) $id)>{{ $name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </li>
                @endforeach
            </ul>
            <div class="form-actions sticky-actions">
                <button class="btn" type="submit"><x-icon name="plus" /> <span>Ajouter les prestations cochées (<span data-check-count>0</span>)</span></button>
            </div>
        </form>
    @endif
@endsection
