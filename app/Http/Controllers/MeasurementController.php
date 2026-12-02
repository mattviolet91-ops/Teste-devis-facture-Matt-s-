<?php

namespace App\Http\Controllers;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\VatRate;
use App\Services\ActivityLogger;
use App\Services\MeasurementCalculator;
use App\Services\QuoteService;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use App\Support\Quantity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Métré de toiture, pignons, façades… et calcul des matériaux (tuiles, peinture, gouttières…). */
class MeasurementController extends Controller
{
    public function __construct(private MeasurementCalculator $calculator, private MaterialLibrary $library) {}

    public function index(Request $request): View
    {
        return view('measurements.index', [
            'measurements' => Measurement::query()->visibleTo($request->user())->with('client')->latest('id')->paginate(30),
        ]);
    }

    public function create(Request $request): View
    {
        $client = $request->integer('client') ? Client::query()->find($request->integer('client')) : null;
        $measurement = new Measurement([
            'client_id' => $client?->id,
            'worksite_id' => $client?->worksites()->value('id'),
            'title' => '',
            'data' => ['margin' => '10', 'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'count' => '1', 'slope_unit' => 'deg']], 'openings' => [], 'lengths' => [], 'materials' => []],
        ]);

        return $this->form($measurement);
    }

    public function store(Request $request): RedirectResponse
    {
        $measurement = new Measurement;
        $measurement->created_by = $request->user()->id;
        $this->fill($measurement, $request);
        $measurement->save();
        ActivityLogger::log('measurement.created', 'Métré créé : '.$measurement->title, $measurement);

        return redirect()->route('measurements.show', $measurement)->with('status', 'Métré enregistré.');
    }

    public function show(Measurement $measurement): View
    {
        return view('measurements.show', [
            'measurement' => $measurement->load('client', 'worksite'),
            'result' => $this->calculator->calculate($measurement->data),
        ]);
    }

    public function edit(Measurement $measurement): View
    {
        return $this->form($measurement);
    }

    public function update(Request $request, Measurement $measurement): RedirectResponse
    {
        $this->fill($measurement, $request);
        $measurement->save();

        return redirect()->route('measurements.show', $measurement)->with('status', 'Métré enregistré.');
    }

    public function destroy(Measurement $measurement): RedirectResponse
    {
        $measurement->delete();
        ActivityLogger::log('measurement.deleted', 'Métré supprimé : '.$measurement->title);

        return redirect()->route('measurements.index')->with('status', 'Métré supprimé.');
    }

    /** Calcul en direct pendant la saisie (aucun enregistrement). */
    public function preview(Request $request): JsonResponse
    {
        $result = $this->calculator->calculate($this->data($request));

        return response()->json(['html' => view('measurements._result', ['result' => $result])->render()]);
    }

    /** Devis brouillon avec une ligne par matériau (quantités du métré, prix du catalogue si relié). */
    public function toQuote(Measurement $measurement, QuoteService $quotes, Settings $settings): RedirectResponse
    {
        if (! $measurement->client_id) {
            return back()->withErrors(['client_id' => 'Choisissez d\'abord le client du métré (bouton « Modifier »).']);
        }
        $result = $this->calculator->calculate($measurement->data);
        $materials = array_filter($result['materials'], fn ($m) => $m['quantity'] > 0);
        if ($materials === []) {
            return back()->withErrors(['materials' => 'Aucun matériau à mettre dans le devis : cochez des matériaux et saisissez les mesures.']);
        }

        $defaultRate = (int) (VatRate::query()->where('is_default', true)->value('rate') ?? 0);
        $catalog = CatalogItem::query()->whereIn('id', array_filter(array_column($materials, 'catalog_item_id')))->get()->keyBy('id');

        $lines = [['type' => 'section', 'title' => Str::limit('Métré : '.$measurement->title, 250, ''), 'quantity' => 0, 'unit_price' => 0, 'vat_rate' => 0]];
        foreach ($materials as $m) {
            $item = $m['catalog_item_id'] ? $catalog->get((int) $m['catalog_item_id']) : null;
            $qty = $m['packs'] ?? $m['quantity'];
            $unit = $m['packs'] !== null ? Str::limit((string) $m['pack_label'], 20, '') : $m['unit'];
            $lines[] = [
                'type' => 'item',
                'title' => $item?->name ?? $m['name'],
                'description' => collect([
                    $item?->description,
                    'Quantité calculée : '.Quantity::format((int) round($m['quantity'] * 1000)).' '.$m['unit'].' ('.$m['detail'].')',
                ])->filter()->implode("\n"),
                'quantity' => (int) round($qty * 1000),
                'unit' => $item?->unit ?? $unit,
                'unit_price' => $item?->unit_price ?? 0,
                'vat_rate' => $item?->vat_rate ?? $defaultRate,
                'discount_percent' => 0,
                'is_optional' => false,
                'is_offered' => false,
                'catalog_item_id' => $item?->id,
            ];
        }

        $quote = $quotes->saveDraft(new Quote(['status' => 'draft']), [
            'client_id' => $measurement->client_id,
            'worksite_id' => $measurement->worksite_id,
            'title' => Str::limit($measurement->title, 255, ''),
            'validity_days' => (int) $settings->get('documents.quote_validity_days', 30),
            'discount_type' => null,
            'discount_value' => 0,
        ], $lines);
        ActivityLogger::log('quote.created', 'Devis créé depuis le métré « '.$measurement->title.' »', $quote);

        $missing = collect($materials)->filter(fn ($m) => ! $m['catalog_item_id'])->count();

        return redirect()->route('quotes.edit', $quote)->with('status', 'Devis préparé depuis le métré.'.($missing ? " Indiquez le prix des $missing ligne(s) à 0 € (ou reliez ces matériaux à votre catalogue dans Réglages → Matériaux)." : ''));
    }

    private function form(Measurement $measurement): View
    {
        return view('measurements.form', [
            'measurement' => $measurement,
            'clients' => Client::query()->with('worksites:id,client_id,label,address,postal_code,city')->alphabetical()->get(),
            'materials' => $this->library->enabled(),
            'result' => $this->calculator->calculate($measurement->data ?? []),
        ]);
    }

    private function fill(Measurement $measurement, Request $request): void
    {
        $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'client_id' => ['nullable', Rule::exists('clients', 'id')],
            'worksite_id' => ['nullable', Rule::exists('worksites', 'id')->where('client_id', $request->input('client_id'))],
        ], ['title.required' => 'Donnez un nom au métré (ex. Maison Dupont, toiture et pignons).']);

        $measurement->fill([
            'title' => trim((string) $request->input('title')),
            'client_id' => $request->input('client_id') ?: null,
            'worksite_id' => $request->input('client_id') ? ($request->input('worksite_id') ?: null) : null,
            'data' => $this->data($request),
        ]);
    }

    /**
     * Saisies du formulaire, nettoyées (textes courts, listes bornées).
     *
     * @return array<string, mixed>
     */
    private function data(Request $request): array
    {
        $clean = fn ($rows, array $keys, int $max) => collect(is_array($rows) ? $rows : [])->take($max)
            ->map(fn ($row) => collect($keys)->mapWithKeys(fn ($k) => [$k => Str::limit(trim((string) (is_array($row) ? ($row[$k] ?? '') : '')), 120, '')])->all())
            ->values()->all();

        $known = array_keys($this->library->all());

        return [
            'margin' => Str::limit(trim((string) $request->input('margin', '0')), 6, ''),
            'surfaces' => $clean($request->input('surfaces'), ['type', 'shape', 'label', 'a', 'b', 'h', 'h2', 'slope', 'slope_unit', 'count'], 60),
            'openings' => $clean($request->input('openings'), ['label', 'w', 'h', 'count', 'surface'], 60),
            'lengths' => $clean($request->input('lengths'), ['type', 'label', 'length', 'count'], 60),
            'materials' => collect((array) $request->input('materials', []))
                ->filter(fn ($m) => is_array($m) && ! empty($m['on']) && in_array($m['key'] ?? '', $known, true))
                ->map(fn ($m) => ['key' => $m['key'], 'coats' => Str::limit(trim((string) ($m['coats'] ?? '')), 3, '')])
                ->values()->all(),
        ];
    }
}
