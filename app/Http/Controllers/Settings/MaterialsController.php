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
        $all = $library->all();

        return view('settings.materials', [
            'materials' => array_filter($all, fn ($m) => ! $m['custom']),
            // Vos matériaux (les supprimés restent seulement pour les anciens métrés).
            'custom' => array_filter($all, fn ($m) => $m['custom'] && ! $m['deleted']),
            // Enregistrés sans leur quantité (avant le contrôle) : ce qu'il manque, d'après ce qui est enregistré.
            'incomplete' => array_filter(array_map(fn ($d) => MaterialLibrary::customMissing((array) $d), $library->custom())),
            'removal' => $library->removal(),
            'difficulty' => $library->difficulty(),
            'suppliers' => array_values((array) $settings->get('metre.suppliers', [])),
            'catalog' => CatalogItem::query()->active()->orderBy('name')->get(['id', 'name', 'unit', 'unit_price']),
        ]);
    }

    public function update(Request $request, Settings $settings, MaterialLibrary $library): RedirectResponse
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
                'detail_cost' => null,
            ];
            // Tuiles et ardoises comptées à l'unité : à la palette (taille, prix, prix à l'unité).
            if (in_array($key, MaterialLibrary::COVERINGS, true) && $default['unit'] === 'u') {
                $values[$key] = self::pallet($row) + $values[$key];
            }
        }

        // Vos matériaux : modifiés, supprimés (gardés pour les anciens métrés), ou ajouté (« Nouveau matériau »).
        $definitions = $library->custom();
        $next = 1 + max([0, ...array_map(fn ($k) => (int) substr((string) $k, 6), array_keys($definitions))]);
        $added = null;
        $incomplete = [];
        foreach ((array) $request->input('custom', []) as $key => $row) {
            $key = (string) $key;
            if (! is_array($row) || ($key !== 'new' && ! isset($definitions[$key]))) {
                continue;
            }
            if ($key === 'new') {
                if (trim((string) ($row['name'] ?? '')) === '') {
                    continue;
                }
                $row['enabled'] = '1';
                $definition = self::customDefinition($row, $catalogIds, null);
            } elseif (! empty($row['delete'])) {
                $definitions[$key] = ['deleted' => true, 'enabled' => false] + $definitions[$key];

                continue;
            } else {
                $previous = $definitions[$key];
                $definition = self::customDefinition($row, $catalogIds, $previous['name'] ?? null);
                // Valeur de calcul effacée sans changer de calcul : l'ancienne reste (jamais 0 sans le vouloir).
                if (($previous['rule'] ?? null) === $definition['rule']) {
                    foreach (['per', 'coverage', 'pureau', 'width'] as $field) {
                        $definition[$field] ??= $previous[$field] ?? null;
                    }
                }
            }
            // Sans sa quantité, le matériau compterait 0 dans chaque métré : pas enregistré (le reste l'est),
            // et le formulaire le garde pour le compléter.
            if ($missing = MaterialLibrary::customMissing($definition)) {
                $incomplete["custom.$key"] = '« '.$definition['name'].' » n\'est pas enregistré : indiquez '.$missing.', sinon le métré compte 1 par défaut.';

                continue;
            }
            if ($key === 'new') {
                $key = 'perso_'.$next++;
                $added = $key;
            }
            $definitions[$key] = $definition;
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

        $settings->set(['metre.materials' => $values, 'metre.removal' => $removal, 'metre.difficulty' => $difficulty, 'metre.suppliers' => $suppliers, MaterialLibrary::CUSTOM_SETTING => $definitions]);
        ActivityLogger::log('settings.materials', 'Matériaux du métré modifiés');

        $status = 'Matériaux enregistrés.'.($added ? ' « '.$definitions[$added]['name'].' » est ajouté à vos matériaux : il est proposé dans le métré.' : '');
        if ($incomplete) {
            // Le reste est enregistré ; le matériau incomplet reste dans le formulaire, à compléter.
            return redirect()->to(route('settings.materials').'#mes-materiaux')->with('status', $status)->withErrors($incomplete)->withInput();
        }

        return back()->with('status', $status);
    }

    /**
     * Palette d'une tuile ou d'une ardoise : tuiles par palette, prix de la palette, prix à l'unité
     * (palette entamée). Sans palette : le prix à l'unité seulement.
     *
     * @param  array<string, mixed>  $row
     * @return array{pack: ?float, pack_label: ?string, cost: ?int, detail_cost: ?int}
     */
    private static function pallet(array $row): array
    {
        $money = fn (string $field) => trim((string) ($row[$field] ?? '')) !== '' ? max(0, (int) Money::parse((string) $row[$field])) : 0;
        $pack = MeasurementCalculator::number($row['pack'] ?? '');
        // « cost » seul (ancienne saisie) : prix du conditionnement s'il y en a un, sinon à l'unité.
        $palletCost = $money('pallet_cost') ?: ($pack > 0 ? $money('cost') : 0);
        $unitCost = $money('unit_cost') ?: ($pack > 0 ? 0 : $money('cost'));
        if ($pack <= 0) {
            return ['pack' => null, 'pack_label' => null, 'cost' => $unitCost ?: null, 'detail_cost' => null];
        }

        return [
            'pack' => $pack,
            'pack_label' => 'palette de '.MeasurementCalculator::format($pack),
            // Sans prix de la palette : celui de ses tuiles à l'unité.
            'cost' => $palletCost ?: ($unitCost ? (int) round($unitCost * $pack) : null),
            'detail_cost' => $unitCost ?: null,
        ];
    }

    /**
     * Un de vos matériaux, tel que saisi dans « Mes matériaux ».
     *
     * @param  array<string, mixed>  $row
     * @param  list<int>  $catalogIds
     * @return array<string, mixed>
     */
    private static function customDefinition(array $row, array $catalogIds, ?string $previousName): array
    {
        $rule = array_key_exists((string) ($row['rule'] ?? ''), MaterialLibrary::CUSTOM_RULES) ? (string) $row['rule'] : 'per';
        $number = fn (string $field) => ($v = MeasurementCalculator::number($row[$field] ?? '')) > 0 ? $v : null;
        $money = fn (string $field) => trim((string) ($row[$field] ?? '')) !== '' ? max(0, (int) Money::parse((string) $row[$field])) : 0;
        $pack = $rule === 'rows' ? self::pallet($row) : [
            'pack' => $number('pack_size'),
            'pack_label' => $number('pack_size') ? (Str::limit(trim((string) ($row['pack_label'] ?? '')), 40, '') ?: null) : null,
            'cost' => $money('cost') ?: null,
            'detail_cost' => null,
        ];

        return [
            'name' => Str::limit(trim((string) ($row['name'] ?? '')), 120, '') ?: ($previousName ?? 'Matériau perso'),
            'category' => array_key_exists((string) ($row['category'] ?? ''), MaterialLibrary::CATEGORIES) ? (string) $row['category'] : 'divers',
            'rule' => $rule,
            'base' => array_key_exists((string) ($row['base'] ?? ''), MaterialLibrary::customBases()) ? (string) $row['base'] : 'surface:roof',
            'per' => match ($rule) {
                'per' => $number('per'),
                'fixed' => $number('fixed'),
                default => null,
            },
            'coverage' => $rule === 'coverage' ? $number('coverage') : null,
            'coats' => $rule === 'coverage' ? max(1, min(9, (int) ($number('coats') ?? 1))) : null,
            // Pureau et largeur utile en cm dans le formulaire, en mètres dans le calcul.
            'pureau' => $rule === 'rows' && $number('pureau') ? $number('pureau') / 100 : null,
            'width' => $rule === 'rows' && $number('width') ? $number('width') / 100 : null,
            'slate' => $rule === 'rows' && ! empty($row['slate']),
            'min_slope' => $rule === 'rows' && $number('min_slope') ? min(500.0, $number('min_slope')) : null,
            'unit' => array_key_exists((string) ($row['unit'] ?? ''), MaterialLibrary::UNITS) ? (string) $row['unit'] : 'u',
            'price' => $money('price') ?: null,
            'catalog_item_id' => in_array((int) ($row['catalog_item_id'] ?? 0), $catalogIds, true) ? (int) $row['catalog_item_id'] : null,
            'enabled' => ! empty($row['enabled']),
            'deleted' => false,
        ] + $pack;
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

        return back()->with('status', 'Valeurs par défaut rétablies (vos matériaux et vos fournisseurs sont gardés).');
    }
}
