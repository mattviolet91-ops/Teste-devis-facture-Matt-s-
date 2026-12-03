{{-- Heures passées sur un chantier, par personne. Attend : $job (JobCostService::job). Gérant seul. --}}
@php
    use App\Services\MeasurementCalculator as Calc;
    use App\Support\Money;
    $team = app(\App\Support\LaborTeam::class);
    $people = $team->people();
    $day = $team->dayHours();
    $ht = $job['franchise'] ? '' : ' HT';
    $hours = $job['work_hours'];
@endphp
<div class="card" id="heures">
    <div class="card-head">
        <h2><x-icon name="clock" class="card-title-icon" /> Heures passées</h2>
        <span class="muted small">{{ Calc::format($job['hours']) }} h{{ $job['labor'] ? ' · '.Money::format($job['labor']).$ht : '' }}</span>
    </div>

    <details @if ($hours->isEmpty() || $errors->hasAny(['hours', 'people', 'worked_on', 'other', 'note'])) open @endif>
        <summary>Ajouter des heures</summary>
        <form method="POST" action="{{ route('expenses.hours.store', $job['project']) }}" class="form-grid cols-2" style="margin-top:.75rem">
            @csrf
            @error('people')<div class="alert alert-error span-2">{{ $message }}</div>@enderror
            <x-field name="worked_on" label="Date" type="date" :value="today()->toDateString()" max="{{ today()->toDateString() }}" required />
            <div class="field">
                <label for="work-hours">Heures de chaque personne</label>
                <input id="work-hours" type="text" inputmode="decimal" name="hours" value="{{ old('hours') }}" placeholder="ex. 7 ou 3,5" required>
                <span class="chips" style="margin-top:.375rem">
                    <button type="button" class="chip" data-set-value="{{ Calc::format($day) }}" data-set-target="work-hours">Journée ({{ Calc::format($day) }} h)</button>
                    <button type="button" class="chip" data-set-value="{{ Calc::format($day / 2) }}" data-set-target="work-hours">Demi-journée</button>
                </span>
                @error('hours')<span class="error">{{ $message }}</span>@enderror
            </div>
            <fieldset class="span-2 choice-list">
                <legend>Qui a travaillé ?</legend>
                @forelse ($people as $person)
                    <label class="check"><input type="checkbox" name="people[]" value="{{ $person['key'] }}" @checked(in_array($person['key'], (array) old('people', []), true))> <span>{{ $person['name'] }} <span class="muted small">{{ $person['rate'] ? Money::format($person['rate']).' / h' : 'coût horaire non renseigné' }}</span></span></label>
                @empty
                    <p class="small muted" style="margin:0">Ajoutez votre équipe et le coût d'une heure de chacun dans <a href="{{ route('settings.labor') }}">Réglages → Main d'œuvre</a>.</p>
                @endforelse
            </fieldset>
            <x-field name="other" label="Autre personne (facultatif)" maxlength="120" placeholder="ex. renfort d'une journée" hint="Sans coût horaire : comptée en heures seulement." />
            <x-field name="note" label="Note (facultatif)" maxlength="160" placeholder="ex. dépose et liteaux" />
            <div class="span-2"><button class="btn" type="submit"><x-icon name="plus" /> Ajouter les heures</button></div>
        </form>
    </details>

    @if ($hours->isNotEmpty())
        <ul class="stat-list" style="margin-top:.5rem">
            @foreach ($hours as $entry)
                <li>
                    <span>{{ $entry->worked_on->format('d/m/Y') }} · {{ $entry->person_name }}
                        <br><span class="muted small">{{ Calc::format($entry->hours) }} h{{ $entry->hourly_cost ? ' × '.Money::format($entry->hourly_cost) : ' · sans coût horaire' }}{{ $entry->note ? ' · '.$entry->note : '' }}</span>
                    </span>
                    <span class="list-meta">
                        <strong>{{ $entry->cost() !== null ? Money::format($entry->cost()) : Calc::format($entry->hours).' h' }}</strong>
                        <form method="POST" action="{{ route('expenses.hours.destroy', $entry) }}" data-confirm="Retirer ces heures ?">
                            @csrf
                            @method('DELETE')
                            <button class="link-btn small" type="submit">Retirer</button>
                        </form>
                    </span>
                </li>
            @endforeach
        </ul>
    @endif
</div>
