<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Services\ActivityLogger;
use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Matériaux du métré : quantités, rendements, conditionnements, lien avec le catalogue. */
class MaterialsController extends Controller
{
    public function edit(MaterialLibrary $library): View
    {
        return view('settings.materials', [
            'materials' => $library->all(),
            'catalog' => CatalogItem::query()->active()->orderBy('name')->get(['id', 'name', 'unit', 'unit_price']),
        ]);
    }

    public function update(Request $request, Settings $settings): RedirectResponse
    {
        $catalogIds = CatalogItem::query()->pluck('id')->all();
        $values = [];
        foreach (MaterialLibrary::DEFAULTS as $key => $default) {
            $row = (array) $request->input("materials.$key", []);
            $number = fn (string $field, float $fallback) => ($v = MeasurementCalculator::number($row[$field] ?? '')) > 0 ? $v : $fallback;
            $values[$key] = [
                'name' => Str::limit(trim((string) ($row['name'] ?? '')), 120, '') ?: $default['name'],
                'per' => $default['mode'] === 'per' ? $number('per', (float) $default['per']) : null,
                'coverage' => $default['mode'] === 'coverage' ? $number('coverage', (float) $default['coverage']) : null,
                'coats' => $default['mode'] === 'coverage' ? max(1, min(9, (int) $number('coats', (float) $default['coats']))) : null,
                'pack' => ($pack = MeasurementCalculator::number($row['pack'] ?? '')) > 0 ? $pack : null,
                'pack_label' => ($pack ?? 0) > 0 ? (Str::limit(trim((string) ($row['pack_label'] ?? '')), 40, '') ?: null) : null,
                'catalog_item_id' => in_array((int) ($row['catalog_item_id'] ?? 0), $catalogIds, true) ? (int) $row['catalog_item_id'] : null,
                'enabled' => ! empty($row['enabled']),
            ];
        }

        $settings->set(['metre.materials' => $values]);
        ActivityLogger::log('settings.materials', 'Matériaux du métré modifiés');

        return back()->with('status', 'Matériaux enregistrés.');
    }

    public function reset(Settings $settings): RedirectResponse
    {
        $settings->set(['metre.materials' => []]);

        return back()->with('status', 'Valeurs par défaut rétablies.');
    }
}
