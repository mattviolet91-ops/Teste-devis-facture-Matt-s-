@extends('settings.layout', ['title' => 'Main d\'œuvre'])

@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\LineInput;
@endphp

@section('settings')
@include('documents._errors')
<form method="POST" action="{{ route('settings.labor') }}">
    @csrf
    @method('PUT')
    <div class="card">
        <div class="card-head"><h2><x-icon name="hard-hat" class="card-title-icon" /> Main d'œuvre</h2><span class="badge">Visible par vous seul</span></div>
        <p class="muted small" style="margin-top:0">Les personnes qui travaillent sur vos chantiers, et le coût d'une heure de chacune (HT, salaire et charges compris). Il sert à calculer la marge réelle d'un chantier à partir des heures passées (page du chantier, menu Plus → Frais).</p>
        @php $rows = old('people', array_map(fn ($p) => ['key' => $p['key'], 'name' => $p['name'], 'rate' => $p['rate'] ? LineInput::money($p['rate']) : ''], $people)); @endphp
        @for ($i = 0; $i < max(3, count($rows) + 2); $i++)
            <div class="line-grid labor-row">
                <input type="hidden" name="people[{{ $i }}][key]" value="{{ $rows[$i]['key'] ?? '' }}">
                <div class="field span-2"><label for="people-{{ $i }}-name">Nom</label><input id="people-{{ $i }}-name" type="text" name="people[{{ $i }}][name]" value="{{ $rows[$i]['name'] ?? '' }}" maxlength="120" placeholder="ex. Ouvrier, apprenti, vous-même"></div>
                <div class="field"><label for="people-{{ $i }}-rate">Coût d'une heure (€ HT)</label><input id="people-{{ $i }}-rate" type="text" inputmode="decimal" name="people[{{ $i }}][rate]" value="{{ $rows[$i]['rate'] ?? '' }}" placeholder="ex. 35"></div>
            </div>
        @endfor
        <p class="small muted">Pour retirer quelqu'un, effacez son nom : les heures déjà saisies gardent son nom et son coût. Un nouveau coût ne s'applique qu'aux heures saisies ensuite.</p>
    </div>

    <div class="card">
        <div class="field" style="max-width:16rem">
            <label for="day_hours">Durée d'une journée de travail (heures)</label>
            <input id="day_hours" type="text" inputmode="decimal" name="day_hours" value="{{ old('day_hours', Calc::format($dayHours)) }}">
            <span class="hint">Pour le bouton « Journée » de la saisie des heures.</span>
        </div>
    </div>

    <div class="form-actions sticky-actions"><button class="btn" type="submit">Enregistrer</button></div>
</form>
@endsection
