<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Services\ActivityLogger;
use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Matériaux du métré : quantités, rendements, pureau et largeur utile, conditionnements,
 * prix d'achat, lien avec le catalogue ; poids de dépose ; fournisseurs.
 */
class MaterialsController extends Controller
{
    public function edit(MaterialLibrary $library, Settings $settings): View
    {
        return view('settings.materials', [
            'materials' => $library->all(),
            'removal' => $library->removal(),
            'difficulty' => $library->difficulty(),
            'suppliers' => array_values((array) $settings->get('metre.suppliers', [])),
            'catalog' => CatalogItem::query()->active()->orderBy('name')->get(['id', 'name', 'unit', 'unit_price']),
        ]);
    }

    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $request->validate([
            'suppliers.*.email' => ['nullable', 'email', 'max:160'],
            'suppliers.*.name' => ['nullable', 'string', 'max:120'],
        ], ['suppliers.*.email.email' => 'Adresse email d\'un fournisseur invalide.']);

        $catalogIds = CatalogItem::query()->pluck('id')->all();
        $values = [];
        foreach (MaterialLibrary::DEFAULTS as $key => $default) {
            $row = (array) $request->input("materials.$key", []);
            $number = fn (string $field, float $fallback) => ($v = MeasurementCalculator::number($row[$field] ?? '')) > 0 ? $v : $fallback;
            $mode = $default['mode'];
            $cost = trim((string) ($row['cost'] ?? '')) !== '' ? Money::parse((string) $row['cost']) : null;
            $values[$key] = [
                'name' => Str::limit(trim((string) ($row['name'] ?? '')), 120, '') ?: $default['name'],
                'per' => in_array($mode, ['per', 'rows'], true) || $default['basis'] === 'count' ? $number('per', (float) $default['per']) : null,
                'coverage' => $mode === 'coverage' ? $number('coverage', (float) $default['coverage']) : null,
                'coats' => $mode === 'coverage' ? max(1, min(9, (int) $number('coats', (float) $default['coats']))) : null,
                // Pureau et largeur utile des tuiles en cm dans le formulaire, en mètres dans le calcul.
                'pureau' => $mode === 'rows' ? $number('pureau', (float) $default['pureau'] * 100) / 100 : null,
                'width' => match ($mode) {
                    'rows' => $number('width', (float) $default['width'] * 100) / 100,
                    'sheets' => $number('width', (float) $default['width']),
                    default => null,
                },
                // Pente minimale de la couverture (notice du fabricant), en % : alerte dans le métré en dessous.
                'min_slope' => in_array($key, MaterialLibrary::COVERINGS, true) && ($slope = MeasurementCalculator::number($row['min_slope'] ?? '')) > 0 ? min(500.0, $slope) : null,
                'pack' => ($pack = MeasurementCalculator::number($row['pack'] ?? '')) > 0 ? $pack : null,
                'pack_label' => ($pack ?? 0) > 0 ? (Str::limit(trim((string) ($row['pack_label'] ?? '')), 40, '') ?: null) : null,
                'cost' => $cost && $cost > 0 ? $cost : null,
                'catalog_item_id' => in_array((int) ($row['catalog_item_id'] ?? 0), $catalogIds, true) ? (int) $row['catalog_item_id'] : null,
                'enabled' => ! empty($row['enabled']),
            ];
        }

        $removal = [];
        foreach (MaterialLibrary::REMOVAL as $kind => [, $kg]) {
            $removal[$kind] = MeasurementCalculator::number($request->input("removal.$kind", '')) ?: (float) $kg;
        }

        // Difficulté du chantier : majoration du temps en % (0 accepté : pas de majoration).
        $difficulty = [];
        foreach (MaterialLibrary::DIFFICULTY as $key => [, , $percent]) {
            $raw = trim((string) $request->input("difficulty.$key", ''));
            $difficulty[$key] = $raw === '' ? (float) $percent : min(200.0, MeasurementCalculator::number($raw));
        }

        $suppliers = collect((array) $request->input('suppliers', []))
            ->map(fn ($s) => ['name' => Str::limit(trim((string) ($s['name'] ?? '')), 120, ''), 'email' => mb_strtolower(trim((string) ($s['email'] ?? '')))])
            ->filter(fn ($s) => $s['email'] !== '')
            ->map(fn ($s) => ['name' => $s['name'] ?: $s['email'], 'email' => $s['email']])
            ->take(10)->values()->all();

        $settings->set(['metre.materials' => $values, 'metre.removal' => $removal, 'metre.difficulty' => $difficulty, 'metre.suppliers' => $suppliers]);
        ActivityLogger::log('settings.materials', 'Matériaux du métré modifiés');

        return back()->with('status', 'Matériaux enregistrés.');
    }

    /** Après un chantier : ajuste la quantité au m² (ou le rendement) d'un matériau selon le réel. */
    public function adjust(Request $request, Settings $settings, MaterialLibrary $library): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', 'in:'.implode(',', array_keys(MaterialLibrary::DEFAULTS))],
            'value' => ['required', 'string', 'max:20'],
        ]);
        $material = $library->all()[$data['key']];
        $field = $material['mode'] === 'coverage' ? 'coverage' : 'per';
        $value = MeasurementCalculator::round(MeasurementCalculator::number($data['value']), 3);
        if ($value <= 0 || in_array($material['mode'], ['rows', 'sheets'], true)) {
            return back()->withErrors(['value' => 'Ajustement impossible pour ce matériau.']);
        }

        $custom = (array) $settings->get('metre.materials', []);
        $custom[$data['key']] = array_merge((array) ($custom[$data['key']] ?? []), [$field => $value]);
        $settings->set(['metre.materials' => $custom]);
        ActivityLogger::log('settings.materials', 'Matériau « '.$material['name'].' » ajusté d\'après un chantier : '.MeasurementCalculator::format($value, 3).($field === 'coverage' ? ' par litre' : ' par unité de surface, de longueur ou par pièce'));

        return back()->with('status', '« '.$material['name'].' » ajusté pour les prochains métrés.');
    }

    public function reset(Settings $settings): RedirectResponse
    {
        $settings->set(['metre.materials' => [], 'metre.removal' => [], 'metre.difficulty' => []]);

        return back()->with('status', 'Valeurs par défaut rétablies (les fournisseurs sont gardés).');
    }
}
