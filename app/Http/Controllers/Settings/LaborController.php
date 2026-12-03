<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\ActivityLogger;
use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\LaborTeam;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Main d'œuvre : les personnes de l'équipe et le coût d'une heure de chacune. */
class LaborController extends Controller
{
    public function edit(LaborTeam $team): View
    {
        return view('settings.labor', ['people' => $team->people(), 'dayHours' => $team->dayHours()]);
    }

    public function update(Request $request, Settings $settings, LaborTeam $team): RedirectResponse
    {
        $request->validate([
            'people' => ['array', 'max:30'],
            'people.*.name' => ['nullable', 'string', 'max:120'],
            'people.*.rate' => ['nullable', 'string', 'max:20'],
            'people.*.key' => ['nullable', 'string', 'max:40'],
            'day_hours' => ['nullable', 'string', 'max:10'],
        ]);

        $known = array_column($team->people(), 'key');
        $people = [];
        foreach ((array) $request->input('people', []) as $i => $row) {
            $name = Str::limit(trim((string) ($row['name'] ?? '')), 120, '');
            if ($name === '') {
                continue; // Nom effacé : la personne est retirée (ses heures déjà saisies restent).
            }
            $rate = trim((string) ($row['rate'] ?? ''));
            $cents = $rate === '' ? null : Money::parse($rate);
            if ($rate !== '' && ($cents === null || $cents < 0 || $cents > 100000)) {
                throw ValidationException::withMessages(["people.$i.rate" => "Coût horaire de « $name » : indiquez un montant en euros, par exemple 35 ou 42,50."]);
            }
            $key = (string) ($row['key'] ?? '');
            $people[] = [
                'key' => in_array($key, $known, true) ? $key : Str::lower(Str::random(10)),
                'name' => $name,
                'rate' => $cents ?: null,
            ];
        }

        $day = MeasurementCalculator::number($request->input('day_hours', ''));
        $settings->set(['labor.team' => $people, 'labor.day_hours' => $day > 0 && $day <= 24 ? $day : 7]);
        ActivityLogger::log('settings.labor', 'Main d\'œuvre modifiée ('.count($people).' personne'.(count($people) > 1 ? 's' : '').')');

        return back()->with('status', 'Main d\'œuvre enregistrée.');
    }
}
