<?php

namespace App\Http\Controllers;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\VatRate;
use App\Services\ActivityLogger;
use App\Services\MeasurementCalculator;
use App\Services\PdfService;
use App\Services\QuoteService;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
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
            'data' => ['margin' => '10', 'surfaces' => [['type' => 'roof', 'shape' => 'rect', 'count' => '1', 'slope_unit' => 'deg']], 'openings' => [], 'lengths' => [], 'materials' => [], 'services' => []],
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
        $result = $this->calculator->calculate($measurement->data);

        return view('measurements.show', [
            'measurement' => $measurement->load('client', 'worksite'),
            'result' => $result,
            'catalog' => $this->catalog()->keyBy('id'),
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

    /** Copie modifiable (même maison, autre variante, ou chantier semblable). */
    public function duplicate(Request $request, Measurement $measurement): RedirectResponse
    {
        $copy = $measurement->replicate(['created_by']);
        $copy->created_by = $request->user()->id;
        $copy->title = Str::limit($measurement->title.' (copie)', 255, '');
        $copy->save();
        ActivityLogger::log('measurement.created', 'Métré copié de « '.$measurement->title.' »', $copy);

        return redirect()->route('measurements.edit', $copy)->with('status', 'Copie créée : modifiez-la puis enregistrez.');
    }

    /** Liste de commande pour le fournisseur : matériaux et conditionnements, sans prix. */
    public function order(Measurement $measurement, Settings $settings): View
    {
        $measurement->load('client', 'worksite');
        $result = $this->calculator->calculate($measurement->data);

        return view('measurements.order', [
            'measurement' => $measurement,
            'materials' => $result['materials'],
            'text' => $this->orderText($measurement, $result['materials'], (string) $settings->get('company.trade_name')),
        ]);
    }

    public function orderPdf(Measurement $measurement, PdfService $pdf): Response
    {
        $measurement->load('client', 'worksite');
        $result = $this->calculator->calculate($measurement->data);

        return response($pdf->renderMaterialsList($measurement, $result['materials']), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->materialsFilename($measurement).'"',
        ]);
    }

    /**
     * Devis brouillon : les prestations choisies (quantités du métré, prix du catalogue)
     * et/ou les matériaux (prix du catalogue s'ils y sont reliés).
     */
    public function toQuote(Request $request, Measurement $measurement, QuoteService $quotes, Settings $settings): RedirectResponse
    {
        if (! $measurement->client_id) {
            return back()->withErrors(['client_id' => 'Choisissez d\'abord le client du métré (bouton « Modifier »).']);
        }
        $result = $this->calculator->calculate($measurement->data);
        $catalog = $this->catalog()->keyBy('id');
        $services = collect($result['services'])->filter(fn ($s) => $s['quantity'] > 0 && $catalog->has($s['catalog_item_id']));
        $materials = collect($result['materials'])->filter(fn ($m) => $m['quantity'] > 0);

        $withServices = $request->boolean('with_services', true) && $services->isNotEmpty();
        $withMaterials = $request->boolean('with_materials', true) && $materials->isNotEmpty();
        if (! $withServices && ! $withMaterials) {
            return back()->withErrors(['materials' => 'Rien à mettre dans le devis : ajoutez des prestations ou cochez des matériaux, et saisissez les mesures.']);
        }

        $defaultRate = (int) (VatRate::query()->where('is_default', true)->value('rate') ?? 0);
        $section = fn (string $title) => ['type' => 'section', 'title' => $title, 'quantity' => 0, 'unit_price' => 0, 'vat_rate' => 0];
        $lines = [];

        if ($withServices) {
            if ($withMaterials) {
                $lines[] = $section('Travaux');
            }
            foreach ($services as $s) {
                $item = $catalog[$s['catalog_item_id']];
                $lines[] = $this->line($item->name, $item->description, $s['quantity'], $item->unit, $item->unit_price, $item->vat_rate ?? $defaultRate, $item->id);
            }
        }

        if ($withMaterials) {
            $lines[] = $section('Fournitures');
            foreach ($materials as $m) {
                $item = $m['catalog_item_id'] ? $catalog->get((int) $m['catalog_item_id']) : null;
                if ($item) {
                    // Même unité que le matériau (ml, m², L…) : la quantité calculée ; sinon le nombre de conditionnements.
                    $sameUnit = $this->unitKey((string) $item->unit) === $this->unitKey($m['unit']);
                    $qty = $sameUnit || $m['packs'] === null ? $m['quantity'] : $m['packs'];
                    $lines[] = $this->line($item->name, $item->description, $qty, $item->unit, $item->unit_price, $item->vat_rate ?? $defaultRate, $item->id);
                } else {
                    $lines[] = $this->line($m['name'], null, $m['packs'] ?? $m['quantity'],
                        $m['packs'] !== null ? Str::limit((string) $m['pack_label'], 20, '') : $m['unit'], 0, $defaultRate, null);
                }
            }
        }

        $quote = $quotes->saveDraft(new Quote(['status' => 'draft']), [
            'client_id' => $measurement->client_id,
            'worksite_id' => $measurement->worksite_id,
            'title' => Str::limit($measurement->title, 255, ''),
            'validity_days' => (int) $settings->get('documents.quote_validity_days', 30),
            'discount_type' => null,
            'discount_value' => 0,
            // Le détail du calcul reste pour vous (notes internes, jamais imprimées).
            'internal_notes' => $this->summary($measurement, $result),
        ], $lines);
        ActivityLogger::log('quote.created', 'Devis créé depuis le métré « '.$measurement->title.' »', $quote);

        $missing = $withMaterials ? $materials->filter(fn ($m) => ! $m['catalog_item_id'] || ! $catalog->has($m['catalog_item_id']))->count() : 0;

        return redirect()->route('quotes.edit', $quote)->with('status', 'Devis préparé depuis le métré.'.($missing ? " Indiquez le prix des $missing fourniture(s) à 0 € (ou reliez ces matériaux à votre bibliothèque dans Réglages → Matériaux)." : ''));
    }

    /** @return array<string, mixed> */
    private function line(string $title, ?string $description, float $quantity, ?string $unit, int $price, int $vatRate, ?int $catalogId): array
    {
        return [
            'type' => 'item',
            'title' => $title,
            'description' => $description,
            'quantity' => (int) round($quantity * 1000),
            'unit' => $unit,
            'unit_price' => $price,
            'vat_rate' => $vatRate,
            'discount_percent' => 0,
            'is_optional' => false,
            'is_offered' => false,
            'catalog_item_id' => $catalogId,
        ];
    }

    /** Unités comparables : « m2 » = « m² », « L » = « l », « m » = « ml ». */
    private function unitKey(string $unit): string
    {
        $unit = mb_strtolower(trim($unit));

        return match ($unit) {
            'm2', 'm²' => 'm²',
            'm', 'ml', 'mètre', 'mètres' => 'ml',
            'l', 'litre', 'litres' => 'l',
            'u', 'unité', 'unités', 'pièce', 'pièces', 'pce', 'pcs' => 'u',
            default => $unit,
        };
    }

    /**
     * Résumé du métré pour les notes internes du devis.
     *
     * @param  array<string, mixed>  $result
     */
    private function summary(Measurement $measurement, array $result): string
    {
        $totals = collect($result['by_surface'])->filter()->map(fn ($v, $t) => MaterialLibrary::SURFACE_TOTALS[$t].' '.MeasurementCalculator::format($v).' m²')
            ->merge(collect($result['by_length'])->filter()->map(fn ($v, $t) => MaterialLibrary::LENGTH_TYPES[$t].' '.MeasurementCalculator::format($v).' ml'));
        $lines = ['Métré « '.$measurement->title.' » : '.$totals->implode(' · ')];
        foreach ($result['materials'] as $m) {
            $lines[] = '- '.$m['name'].' : '.MeasurementCalculator::format($m['quantity']).' '.$m['unit'].($m['packs'] !== null ? ' ('.$m['packs'].' × '.$m['pack_label'].')' : '').' — '.$m['detail'];
        }

        return Str::limit(implode("\n", $lines), 5000, '');
    }

    /**
     * Texte de la liste de commande (SMS, WhatsApp, email).
     *
     * @param  list<array<string, mixed>>  $materials
     */
    private function orderText(Measurement $measurement, array $materials, string $company): string
    {
        $address = $measurement->worksite?->fullAddress() ?: $measurement->client?->fullAddress();
        $lines = array_values(array_filter([
            'Commande de matériaux'.($company !== '' ? ' — '.$company : ''),
            'Chantier : '.$measurement->title,
            $address ? 'Livraison : '.$address : null,
            '',
        ], fn ($l) => $l !== null));
        foreach ($materials as $m) {
            $lines[] = '- '.$m['name'].' : '.($m['packs'] !== null
                ? $m['packs'].' × '.$m['pack_label'].' ('.MeasurementCalculator::format($m['quantity']).' '.$m['unit'].')'
                : MeasurementCalculator::format($m['quantity']).' '.$m['unit']);
        }

        return str_replace("\u{202F}", ' ', implode("\n", $lines));
    }

    /** @return Collection<int, CatalogItem> */
    private function catalog(): Collection
    {
        return CatalogItem::query()->active()->orderBy('name')->get(['id', 'name', 'description', 'unit', 'unit_price', 'vat_rate']);
    }

    private function form(Measurement $measurement): View
    {
        return view('measurements.form', [
            'measurement' => $measurement,
            'clients' => Client::query()->with('worksites:id,client_id,label,address,postal_code,city')->alphabetical()->get(),
            'materials' => $this->library->enabled(),
            'library' => $this->library->all(),
            'catalog' => $this->catalog(),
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
            'services' => $clean($request->input('services'), ['catalog_item_id', 'basis', 'qty'], 30),
            'materials' => collect((array) $request->input('materials', []))
                ->filter(fn ($m) => is_array($m) && ! empty($m['on']) && in_array($m['key'] ?? '', $known, true))
                ->map(fn ($m) => ['key' => $m['key'], 'coats' => Str::limit(trim((string) ($m['coats'] ?? '')), 3, '')])
                ->values()->all(),
        ];
    }
}
