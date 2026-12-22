@extends('layouts.app', ['title' => 'Doublons de la bibliothèque'])

@php
    use App\Support\Money;
    use Illuminate\Support\Str;
@endphp

@section('content')
    <div class="page-head">
        <div>
            <h1>Doublons de la bibliothèque</h1>
            <p>Les prestations enregistrées plusieurs fois, sous le même nom ou presque. Pour chaque groupe, cochez celle à garder : les autres sont supprimées, et ce qui les utilisait passe à celle gardée (lignes de devis et factures, rappels d'entretien, matériaux du métré). Le texte de vos devis et factures ne change pas.</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('catalog.index') }}"><x-icon name="chevron-left" /> Prestations</a>
    </div>

    @if (! count($groups))
        <div class="card empty"><x-icon name="check-circle" /><h2>Aucun doublon</h2>
            <p class="muted">Chaque prestation n'est enregistrée qu'une fois dans la bibliothèque.</p></div>
    @else
        <form method="POST" action="{{ route('catalog.duplicates.merge') }}" data-confirm="Supprimer les doublons choisis ? Celle que vous gardez les remplace ; vos devis et factures ne changent pas.">
            @csrf
            @error('keep')<p class="field"><span class="error" role="alert">{{ $message }}</span></p>@enderror
            <p class="muted small">{{ count($groups) }} groupe{{ count($groups) > 1 ? 's' : '' }} de doublons possibles. Celle cochée d'avance est la plus utilisée dans vos devis et factures.</p>
            @foreach ($groups as $g => $group)
                @php $first = $group['items']->first(); @endphp
                <fieldset class="card dup-group">
                    <legend><strong>« {{ $first->name }} »</strong> <span class="muted small">· {{ $group['items']->count() }} prestations</span></legend>
                    <ul class="list">
                        @foreach ($group['items'] as $item)
                            @php $uses = $group['uses'][$item->id] ?? 0; @endphp
                            <li>
                                <label class="check">
                                    <input type="radio" name="keep[{{ $group['key'] }}]" value="{{ $item->id }}" @checked((string) old('keep.'.$group['key'], (string) $first->id) === (string) $item->id)>
                                    <span>
                                        <strong>{{ $item->name }}</strong>
                                        <span class="amount">{{ $item->unit_price ? Money::format($item->unit_price) : 'Prix à saisir' }}</span> <span class="muted small">/ {{ $units[$item->unit] ?? $item->unit }}</span>
                                        @unless ($item->is_active)<span class="badge">Masquée</span>@endunless
                                        <br><span class="muted small">{{ $item->category?->name ?? 'Sans catégorie' }}@if ($item->vat_rate !== null) · TVA {{ $vatRates[$item->vat_rate] ?? str_replace('.', ',', (string) ($item->vat_rate / 100)).' %' }}@endif @if ($item->maintenance_months) · relance d'entretien après {{ $item->maintenance_months }} mois @endif · {{ $uses ? 'utilisée dans '.$uses.' ligne'.($uses > 1 ? 's' : '').' de devis ou factures' : 'jamais utilisée dans un devis' }}</span>
                                        @if (trim((string) $item->description) !== '')<br><span class="muted small">{{ Str::limit(str_replace("\n", ' · ', (string) $item->description), 160) }}</span>@endif
                                    </span>
                                </label>
                            </li>
                        @endforeach
                        <li>
                            <label class="check">
                                <input type="radio" name="keep[{{ $group['key'] }}]" value="distinct" @checked(old('keep.'.$group['key']) === 'distinct')>
                                <span>Ce ne sont pas des doublons : tout garder <span class="muted small">(ce groupe ne sera plus proposé)</span></span>
                            </label>
                        </li>
                    </ul>
                </fieldset>
            @endforeach
            <div class="form-actions sticky-actions">
                <button class="btn" type="submit"><x-icon name="trash" /> Garder celles cochées, supprimer les doublons</button>
            </div>
        </form>
    @endif
@endsection
