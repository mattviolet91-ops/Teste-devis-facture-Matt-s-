<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\WorkHour;
use App\Services\ActivityLogger;
use App\Services\MeasurementCalculator;
use App\Support\LaborTeam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Heures passées sur un chantier : une ligne par personne, au coût horaire de la personne. */
class WorkHourController extends Controller
{
    public function store(Request $request, Project $project, LaborTeam $team): RedirectResponse
    {
        $data = $request->validate([
            'worked_on' => ['required', 'date', 'before_or_equal:today', 'after:2000-01-01'],
            'hours' => ['required', 'string', 'max:10'],
            'people' => ['array', 'max:30'],
            'people.*' => ['string', 'max:40'],
            'other' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:160'],
        ], [
            'worked_on.before_or_equal' => 'La date ne peut pas être dans le futur.',
            'hours.required' => 'Indiquez le nombre d\'heures, par exemple 7 ou 3,5.',
        ], ['worked_on' => 'date', 'hours' => 'heures']);

        $hours = MeasurementCalculator::round(MeasurementCalculator::number($data['hours']));
        if ($hours <= 0 || $hours > 24) {
            throw ValidationException::withMessages(['hours' => 'Indiquez les heures de chaque personne pour ce jour, entre 0,25 et 24.']);
        }

        $who = [];
        foreach (array_unique((array) ($data['people'] ?? [])) as $key) {
            if ($person = $team->find($key)) {
                $who[] = ['person_key' => $person['key'], 'person_name' => $person['name'], 'hourly_cost' => $person['rate']];
            }
        }
        $other = Str::limit(trim((string) ($data['other'] ?? '')), 120, '');
        if ($other !== '') {
            $who[] = ['person_key' => null, 'person_name' => $other, 'hourly_cost' => null];
        }
        if (! $who) {
            throw ValidationException::withMessages(['people' => 'Cochez qui a travaillé (ou écrivez un nom).']);
        }

        foreach ($who as $person) {
            WorkHour::query()->create($person + [
                'project_id' => $project->id,
                'worked_on' => $data['worked_on'],
                'hours' => $hours,
                'note' => ($note = trim((string) ($data['note'] ?? ''))) !== '' ? $note : null,
            ]);
        }
        ActivityLogger::log('work_hours.created', count($who).' × '.MeasurementCalculator::format($hours).' h le '.date('d/m/Y', strtotime($data['worked_on'])).' : '.implode(', ', array_column($who, 'person_name')), $project);

        return redirect()->to(route('expenses.project', $project).'#heures')->with('status', 'Heures ajoutées.');
    }

    public function destroy(WorkHour $workHour): RedirectResponse
    {
        $project = $workHour->project;
        $workHour->delete();

        return redirect()->to(route('expenses.project', $project).'#heures')->with('status', 'Heures retirées.');
    }
}
