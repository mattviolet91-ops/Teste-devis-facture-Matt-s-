<?php

namespace App\Http\Controllers;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\VatRate;
use App\Services\ActivityLogger;
use App\Services\EmailService;
use App\Services\MeasurementCalculator;
use App\Services\PdfService;
use App\Services\PhotoService;
use App\Services\QuoteService;
use App\Services\Settings;
use App\Support\MaterialLibrary;
use App\Support\MeasurementQuote;
use App\Support\Money;
use App\Support\RoofModelFix;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Métré de toiture, pignons, façades… et calcul des matériaux (tuiles, peinture, gouttières…). */
class MeasurementController extends Controller
{
    /** @var list<string> Matériaux ajoutés au métré et gardés dans « Mes matériaux » à cet enregistrement. */
    private array $kept = [];

    public function __construct(private MeasurementCalculator $calculator, private MaterialLibrary $library) {}

    /** « « Mortier » ajouté à vos matériaux. » après l'enregistrement, ou rien. */
    private function keptMessage(): string
    {
        return $this->kept ? ' « '.implode(' », « ', $this->kept).' » '.(count($this->kept) > 1 ? 'ajoutés' : 'ajouté').' à vos matériaux (Réglages → Matériaux).' : '';
    }

    public function index(Request $request): View
    {
        return view('measurements.index', [
            'measurements' => Measurement::query()->visibleTo($request->user())->with('client')->latest('id')->paginate(30),
            // Faits avec un ancien modèle d'appentis, de toit en L ou de mansarde qui comptait faux.
            'fixes' => RoofModelFix::pending($request->user()),
        ]);
    }

    public function create(Request $request): Response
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

        return redirect()->route('measurements.show', $measurement)->with('status', 'Métré enregistré.'.$this->keptMessage().$this->saveAerialImages($measurement, $request));
    }

    public function show(Request $request, Measurement $measurement): View
    {
        $measurement->load('client', 'worksite', 'photos');
        $result = $this->calculator->calculate($measurement->data);
        $catalog = $this->catalog()->keyBy('id');
        // Ancien modèle de toiture : correction proposée (le débord de toit est demandé si le métré ne le garde pas).
        $fix = RoofModelFix::for($measurement);
        $overhang = $fix && $fix['ask'] ? RoofModelFix::overhang($request->query('debord')) : null;
        if ($overhang !== null) {
            $fix = RoofModelFix::for($measurement, $overhang) ?? $fix;
        }

        return view('measurements.show', [
            'measurement' => $measurement,
            'result' => $result,
            'catalog' => $catalog,
            'library' => $this->library->all(),
            'quotes' => $measurement->quotes()->visibleTo(auth()->user())->latest('id')->get(),
            'fix' => $fix,
            'overhang' => $overhang,
            'changes' => $fix && ! $fix['ask'] ? RoofModelFix::changes($result, $this->calculator->calculate($fix['data']), $catalog) : null,
        ]);
    }

    /** Ancien modèle de toiture : corriger le métré, le laisser tel quel, ou revenir à ses anciennes surfaces. */
    public function fix(Request $request, Measurement $measurement): RedirectResponse
    {
        $choice = $request->input('choix');
        [$done, $status, $warning] = match ($choice) {
            'laisser' => [RoofModelFix::keep($measurement), 'Métré laissé tel quel.', 'Rien à corriger dans ce métré.'],
            'annuler' => [RoofModelFix::undo($measurement), 'Anciennes surfaces remises.', 'Ce métré a été modifié depuis : ses anciennes surfaces ne peuvent plus être remises.'],
            default => [RoofModelFix::apply($measurement, RoofModelFix::overhang($request->input('debord'))), 'Métré corrigé.', 'Rien à corriger dans ce métré.'],
        };
        $page = redirect()->route('measurements.show', $measurement);
        if (! $done) {
            return $page->with('warning', $warning);
        }
        ActivityLogger::log('measurement.updated', rtrim($status, '.').' : '.$measurement->title, $measurement);

        return $page->with('status', $status)->with('roof_fixed', $choice === null);
    }

    public function edit(Measurement $measurement): Response
    {
        return $this->form($measurement);
    }

    public function update(Request $request, Measurement $measurement): RedirectResponse
    {
        $this->fill($measurement, $request);
        $measurement->save();

        return redirect()->route('measurements.show', $measurement)->with('status', 'Métré enregistré.'.$this->keptMessage().$this->saveAerialImages($measurement, $request));
    }

    /**
     * Images des tracés de la vue aérienne (JPEG dessiné dans le téléphone) : rangées comme
     * photos du client, reliées au métré et imprimées en annexe du devis.
     */
    private function saveAerialImages(Measurement $measurement, Request $request): string
    {
        $images = array_slice(array_filter((array) $request->input('aerial_images', []), 'is_array'), 0, 5);
        if (! $images) {
            return '';
        }
        $measurement->loadMissing('client', 'worksite');
        if (! $measurement->client) {
            return ' Image de la vue aérienne non gardée : choisissez le client du métré (elle est rangée sur sa fiche).';
        }

        $photos = app(PhotoService::class);
        $position = (int) $measurement->photos()->max('position');
        $ids = [];
        foreach ($images as $image) {
            $data = (string) ($image['data'] ?? '');
            $prefix = 'data:image/jpeg;base64,';
            $binary = str_starts_with($data, $prefix) ? base64_decode(substr($data, strlen($prefix)), true) : false;
            $info = $binary !== false && strlen($binary) <= 6 * 1024 * 1024 ? @getimagesizefromstring($binary) : false;
            if (! $info || $info[2] !== IMAGETYPE_JPEG) {
                continue;
            }
            $path = tempnam(sys_get_temp_dir(), 'vue-aerienne');
            file_put_contents($path, $binary);
            try {
                $caption = Str::limit('Vue aérienne (IGN)'.(($text = trim((string) ($image['caption'] ?? ''))) !== '' ? ' — '.$text : ''), 255, '');
                $photo = $photos->store(new UploadedFile($path, 'vue-aerienne.jpg', 'image/jpeg', null, true), $measurement->client, $measurement->worksite, 'autre', $caption);
            } catch (\RuntimeException) {
                continue;
            } finally {
                @unlink($path);
            }
            $measurement->photos()->attach($photo->id, ['position' => ++$position]);
            $ids[] = $photo->id;
        }
        if (! $ids) {
            return '';
        }
        $data = $measurement->data;
        $data['aerial_photos'] = array_values(array_unique(array_merge(array_map('intval', (array) ($data['aerial_photos'] ?? [])), $ids)));
        $measurement->data = $data;
        $measurement->save();
        ActivityLogger::log('photo.added', count($ids).' image(s) de la vue aérienne ajoutée(s) au métré', $measurement);

        return ' Image de la vue aérienne gardée (photos du métré).';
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
        $data = $copy->data;
        unset($data['actuals']);
        // Ancien modèle de toiture : la copie d'un métré juste (ou corrigé) est juste, celle d'un métré à corriger est
        // à corriger ; les anciennes surfaces gardées avec l'original ne suivent pas. Sans modèle, rien à marquer.
        $fix = RoofModelFix::for($measurement);
        unset($data['roof_fix']);
        if ($fix ? $fix['kept'] : (! empty($data['house']) || RoofModelFix::find($data))) {
            $data['roof_fix'] = ['state' => $fix ? 'kept' : 'done'];
        }
        // Variante : la copie garde le lien vers l'original, pour les comparer.
        $data['copied_from'] = $measurement->id;
        $copy->data = $data;
        $copy->save();
        ActivityLogger::log('measurement.created', 'Métré copié de « '.$measurement->title.' »', $copy);

        return redirect()->route('measurements.edit', $copy)->with('status', 'Copie créée : modifiez-la (autre couverture, autres options…) puis enregistrez. « Comparer » montre ensuite les deux variantes côte à côte.');
    }

    /** Liste de commande pour le fournisseur : matériaux et conditionnements, sans prix. */
    public function order(Measurement $measurement, Settings $settings): View
    {
        $measurement->load('client', 'worksite');
        $result = $this->calculator->calculate($measurement->data);
        $materials = $this->orderMaterials($result);

        $company = (string) $settings->get('company.trade_name');

        return view('measurements.order', [
            'measurement' => $measurement,
            'materials' => $materials,
            'text' => $this->orderText($measurement, $materials, $company),
            'company' => $company,
            'suppliers' => array_values((array) $settings->get('metre.suppliers', [])),
        ]);
    }

    public function orderPdf(Measurement $measurement, PdfService $pdf): Response
    {
        $measurement->load('client', 'worksite');

        return response($pdf->renderMaterialsList($measurement, $this->orderMaterials($this->calculator->calculate($measurement->data))), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$pdf->materialsFilename($measurement).'"',
        ]);
    }

    /** Liste de commande envoyée par email au fournisseur, seulement quand on appuie sur « Envoyer ». */
    public function sendOrder(Request $request, Measurement $measurement, EmailService $emails, PdfService $pdf, Settings $settings): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', 'email', 'max:160'],
            'message' => ['required', 'string', 'max:5000'],
        ], [], ['to' => 'adresse email du fournisseur', 'message' => 'message']);
        if (! $measurement->client) {
            return back()->withErrors(['to' => 'Choisissez d\'abord le client du métré (bouton « Modifier ») : l\'envoi est rangé dans son historique.']);
        }

        $materials = $this->orderMaterials($this->calculator->calculate($measurement->data));
        $log = $emails->send($measurement->client, null, [$data['to']], [], 'Commande de matériaux — '.$measurement->title.' — '.$settings->get('company.trade_name'),
            $data['message'], false, false, null, null,
            ['content' => $pdf->renderMaterialsList($measurement->loadMissing('worksite'), $materials), 'name' => $pdf->materialsFilename($measurement)]);

        return $log->isSent()
            ? back()->with('status', 'Liste envoyée à '.$data['to'].'.')
            : back()->withErrors(['to' => 'L\'email n\'est pas parti : '.$log->error])->withInput();
    }

    /** Après le chantier : quantités réellement utilisées, pour comparer avec le calcul. */
    public function actuals(Request $request, Measurement $measurement): RedirectResponse
    {
        $data = $measurement->data;
        $data['actuals'] = collect((array) $request->input('actuals', []))
            ->filter(fn ($v, $k) => (isset($this->library->all()[$k]) || preg_match('/^libre-\d+$/', (string) $k)) && trim((string) $v) !== '')
            ->map(fn ($v) => Str::limit(trim((string) $v), 20, ''))
            ->all();
        $measurement->data = $data;
        $measurement->save();

        return redirect()->to(route('measurements.show', $measurement).'#reel')->with('status', 'Quantités réelles enregistrées.');
    }

    /** Devis : métré lié et surfaces en annexe du PDF (tant que le PDF peut encore changer). */
    public function annex(Request $request, Quote $quote, PdfService $pdf): RedirectResponse
    {
        abort_unless($quote->photosEditable(), 403, 'Le devis est accepté : son PDF ne change plus.');
        $id = $request->integer('measurement_id') ?: null;
        $measurement = $id ? Measurement::query()->visibleTo($request->user())->where('client_id', $quote->client_id)->find($id) : null;
        $quote->forceFill([
            'measurement_id' => $measurement?->id,
            'measurement_annex' => $measurement !== null && $request->boolean('measurement_annex'),
        ])->save();
        if (! $quote->isDraft()) {
            $pdf->freeze($quote->fresh());
        }

        return back()->with('status', $quote->measurement_annex ? 'Les surfaces du métré seront imprimées en annexe du PDF.' : 'Pas de métré en annexe du PDF.');
    }

    /**
     * Devis brouillon : les prestations choisies (quantités du métré, prix du catalogue)
     * et/ou les matériaux (prix du catalogue s'ils y sont reliés) ; les options deviennent
     * des lignes « Option » ; durée, déchets et annexe du métré remplis.
     */
    public function toQuote(Request $request, Measurement $measurement, QuoteService $quotes, Settings $settings): RedirectResponse
    {
        if (! $measurement->client_id) {
            return back()->withErrors(['client_id' => 'Choisissez d\'abord le client du métré (bouton « Modifier »).']);
        }
        $result = $this->calculator->calculate($measurement->data);
        $catalog = $this->catalog()->keyBy('id');
        $parts = $this->quoteParts($result, $catalog, $request->boolean('with_services', true), $request->boolean('with_materials', true), false, $request->boolean('with_difficulty', true));
        if (! $parts['services'] && ! $parts['materials']) {
            return back()->withErrors(['materials' => 'Rien à mettre dans le devis : ajoutez des prestations ou cochez des matériaux, et saisissez les mesures.']);
        }

        $lines = $this->linesFor($parts);

        $quote = $quotes->saveDraft(new Quote(['status' => 'draft']), $this->quoteHeader($measurement, $result, $settings, [
            'measurement_annex' => $request->boolean('with_annex', true) && collect($result['surfaces'])->sum('area') > 0,
            // Le détail du calcul reste pour vous (notes internes, jamais imprimées).
            'internal_notes' => $this->summary($measurement, $result),
        ]), $lines);
        ActivityLogger::log('quote.created', 'Devis créé depuis le métré « '.$measurement->title.' »', $quote);

        return redirect()->route('quotes.edit', $quote)->with('status', 'Devis préparé depuis le métré.'.$this->missingPrices($parts['missing']));
    }

    /**
     * Deux variantes comparées (ex. tuiles ou bac acier) : deux propositions pour le même
     * travail, envoyées ensemble au client qui en accepte une (les autres : « Non retenu »).
     */
    public function toQuoteVariants(Request $request, Measurement $measurement, QuoteService $quotes, Settings $settings): RedirectResponse
    {
        $other = Measurement::query()->visibleTo($request->user())->whereKeyNot($measurement->id)->find($request->integer('other'));
        if (! $measurement->client_id) {
            return back()->withErrors(['client_id' => 'Choisissez d\'abord le client du métré (bouton « Modifier »).']);
        }
        if (! $other || ($other->client_id && (int) $other->client_id !== (int) $measurement->client_id)) {
            return back()->withErrors(['other' => 'Choisissez une deuxième variante du même client (ou sans client).']);
        }

        $catalog = $this->catalog()->keyBy('id');
        $variants = [];
        foreach ([$measurement, $other] as $variant) {
            $result = $this->calculator->calculate($variant->data);
            $parts = $this->quoteParts($result, $catalog, true, true);
            if (! $parts['services'] && ! $parts['materials']) {
                return back()->withErrors(['other' => 'Le métré « '.$variant->title.' » n\'a rien à mettre dans un devis (prestations ou matériaux).']);
            }
            $variants[] = [$variant, $result, $parts];
        }

        $group = (string) Str::uuid();
        $made = [];
        $missing = 0;
        foreach ($variants as [$variant, $result, $parts]) {
            $made[] = $quotes->saveDraft(new Quote(['status' => 'draft']), $this->quoteHeader($variant, $result, $settings, [
                // Même client et même chantier pour les deux propositions.
                'client_id' => $measurement->client_id,
                'worksite_id' => $measurement->worksite_id,
                'title' => Str::limit($measurement->title, 255, ''),
                'proposal_group' => $group,
                'proposal_label' => Str::limit($variant->title, 120, ''),
                'measurement_annex' => collect($result['surfaces'])->sum('area') > 0,
                'internal_notes' => $this->summary($variant, $result),
            ]), $this->linesFor($parts));
            $missing += $parts['missing'];
        }
        ActivityLogger::log('quote.created', 'Deux propositions préparées depuis les métrés « '.$measurement->title.' » et « '.$other->title.' »', $made[0]);

        return redirect()->route('quotes.show', $made[0])->with('status', 'Deux propositions préparées pour le même travail : A « '.$made[0]->proposal_label.' » et B « '.$made[1]->proposal_label.' ». Vérifiez-les (renommez la méthode si besoin), puis envoyez : elles partent ensemble et le client en accepte une.'.$this->missingPrices($missing));
    }

    /**
     * Lignes du devis : prestations puis fournitures, chacune sous son titre si les deux sont là.
     *
     * @param  array{services: list<array<string, mixed>>, materials: list<array<string, mixed>>, missing: int}  $parts
     * @return list<array<string, mixed>>
     */
    private function linesFor(array $parts): array
    {
        $lines = [];
        if ($parts['services']) {
            if ($parts['materials']) {
                $lines[] = $this->section('Travaux');
            }
            array_push($lines, ...$parts['services']);
        }
        if ($parts['materials']) {
            $lines[] = $this->section('Fournitures');
            array_push($lines, ...$parts['materials']);
        }

        return $lines;
    }

    /** Page côte à côte : deux métrés (variantes d'un même chantier) comparés. */
    public function compare(Request $request, Measurement $measurement): View
    {
        $user = $request->user();
        $candidates = Measurement::query()->visibleTo($user)->whereKeyNot($measurement->id)
            ->orderByRaw('CASE WHEN client_id = ? THEN 0 ELSE 1 END', [(int) $measurement->client_id])
            ->latest('id')->limit(60)->get(['id', 'title', 'client_id', 'created_by', 'updated_at']);
        $other = $request->integer('avec') ? Measurement::query()->visibleTo($user)->whereKeyNot($measurement->id)->find($request->integer('avec')) : null;
        $catalog = $this->catalog()->keyBy('id');

        return view('measurements.compare', [
            'measurement' => $measurement->loadMissing('client'),
            'other' => $other?->loadMissing('client'),
            'candidates' => $candidates,
            'a' => $this->variant($measurement, $catalog),
            'b' => $other ? $this->variant($other, $catalog) : null,
        ]);
    }

    /**
     * Chiffres d'une variante pour la comparaison : résultat, montants HT estimés.
     *
     * @param  Collection<int, CatalogItem>  $catalog
     * @return array<string, mixed>
     */
    private function variant(Measurement $measurement, Collection $catalog): array
    {
        $result = $this->calculator->calculate($measurement->data);
        $services = $this->firmServices($result, $catalog);
        $services += $this->plusValue($result, $services);
        $firm = collect($result['materials'])->reject(fn ($m) => $m['option']);
        $selling = $firm->sum(fn ($m) => (int) MeasurementQuote::selling($m, $m['catalog_item_id'] ? $catalog->get((int) $m['catalog_item_id']) : null));

        return [
            'result' => $result,
            'services' => (int) $services,
            'selling' => (int) $selling,
            'price' => (int) $services + (int) $selling,
            'unpriced' => $firm->filter(fn ($m) => $m['quantity'] > 0 && ! ($m['catalog_item_id'] && $catalog->has($m['catalog_item_id'])))->count(),
        ];
    }

    /**
     * Lignes de devis d'un métré : prestations (prix de la bibliothèque) et fournitures.
     *
     * @param  array<string, mixed>  $result
     * @param  Collection<int, CatalogItem>  $catalog
     * @return array{services: list<array<string, mixed>>, materials: list<array<string, mixed>>, missing: int}
     */
    private function quoteParts(array $result, Collection $catalog, bool $withServices, bool $withMaterials, bool $allOptional = false, bool $withDifficulty = true): array
    {
        $defaultRate = (int) (VatRate::query()->where('is_default', true)->value('rate') ?? 0);
        $services = [];
        $materials = [];
        $missing = 0;

        if ($withServices) {
            $firstRate = null;
            foreach ($result['services'] as $s) {
                if ($s['quantity'] <= 0 || ! $catalog->has($s['catalog_item_id'])) {
                    continue;
                }
                $item = $catalog[$s['catalog_item_id']];
                $services[] = $this->line($item->name, $item->description, $s['quantity'], $item->unit, $item->unit_price, $item->vat_rate ?? $defaultRate, $item->id, $allOptional || $s['option']);
                $firstRate ??= $s['option'] ? null : ($item->vat_rate ?? $defaultRate);
            }
            // Chantier difficile (pente forte, hauteur, accès) : plus-value sur la main d'œuvre, en ligne du devis.
            $plus = $withDifficulty ? $this->plusValue($result, $this->firmServices($result, $catalog)) : 0;
            if ($plus > 0) {
                $services[] = $this->line('Plus-value pour difficulté du chantier', ucfirst(implode(', ', $result['time']['extra_labels'])).' : +'.MeasurementCalculator::format($result['time']['extra'], 1).' % sur la main d\'œuvre', 1, 'forfait', $plus, $firstRate ?? $defaultRate, null, $allOptional);
            }
        }
        if ($withMaterials) {
            foreach ($result['materials'] as $m) {
                if ($m['quantity'] <= 0) {
                    continue;
                }
                $item = $m['catalog_item_id'] ? $catalog->get((int) $m['catalog_item_id']) : null;
                $quantity = MeasurementQuote::quantity($m, $item);
                if ($item) {
                    $materials[] = $this->line($item->name, $item->description, $quantity, $item->unit, $item->unit_price, $item->vat_rate ?? $defaultRate, $item->id, $allOptional || $m['option']);
                } else {
                    // Sans prestation reliée : votre prix de vente s'il est donné (par unité), sinon 0 € à compléter.
                    $price = (int) ($m['price'] ?? 0);
                    $missing += $price > 0 ? 0 : 1;
                    $byPack = $m['packs'] !== null && empty($m['loose']) && $price <= 0;
                    $unit = $byPack ? Str::limit((string) $m['pack_label'], 20, '') : $m['unit'];
                    $materials[] = $this->line($m['name'], null, $quantity, $unit, $price, $defaultRate, null, $allOptional || $m['option']);
                }
            }
        }

        return ['services' => $services, 'materials' => $materials, 'missing' => $missing];
    }

    /**
     * Montant HT des prestations du métré, hors options (prix de la bibliothèque).
     *
     * @param  array<string, mixed>  $result
     * @param  Collection<int, CatalogItem>  $catalog
     */
    private function firmServices(array $result, Collection $catalog): int
    {
        return (int) collect($result['services'])->filter(fn ($s) => ! $s['option'] && $s['quantity'] > 0 && $catalog->has($s['catalog_item_id']))
            ->sum(fn ($s) => (int) round($s['quantity'] * $catalog[$s['catalog_item_id']]->unit_price));
    }

    /** Plus-value pour chantier difficile : même pourcentage que la majoration du temps, sur la main d'œuvre. */
    private function plusValue(array $result, int $services): int
    {
        $extra = (float) ($result['time']['extra'] ?? 0);

        return $extra > 0 && $services > 0 ? (int) round($services * $extra / 100) : 0;
    }

    /** @return array<string, mixed> */
    private function section(string $title): array
    {
        return ['type' => 'section', 'title' => $title, 'quantity' => 0, 'unit_price' => 0, 'vat_rate' => 0];
    }

    /**
     * En-tête du devis préparé depuis un métré : client, chantier, durée, déchets, métré relié.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function quoteHeader(Measurement $measurement, array $result, Settings $settings, array $extra): array
    {
        return $extra + [
            'client_id' => $measurement->client_id,
            'worksite_id' => $measurement->worksite_id,
            'title' => Str::limit($measurement->title, 255, ''),
            'validity_days' => (int) $settings->get('documents.quote_validity_days', 30),
            'discount_type' => null,
            'discount_value' => 0,
            'work_duration' => $this->duration($result['time']),
            'waste_estimate' => $this->waste($result['removal']),
            'measurement_id' => $measurement->id,
        ];
    }

    private function missingPrices(int $missing): string
    {
        return $missing ? " Indiquez le prix des $missing fourniture(s) à 0 € (ou reliez ces matériaux à votre bibliothèque dans Réglages → Matériaux)." : '';
    }

    /** « environ 2,5 jours (2 personnes) » pour la durée du devis, ou null. */
    private function duration(array $time): ?string
    {
        if ($time['days'] <= 0) {
            return null;
        }

        return 'environ '.MeasurementCalculator::format($time['days'], 1).' jour'.($time['days'] > 1 ? 's' : '').' ('.$time['team'].' personne'.($time['team'] > 1 ? 's' : '').')';
    }

    /** Mention des déchets de dépose pour le devis, ou null. */
    private function waste(?array $removal): ?string
    {
        if (! $removal) {
            return null;
        }

        // « Plaques fibrociment (amiante possible) » : la précision entre parenthèses est remplacée par la filière.
        $label = mb_strtolower((string) preg_replace('/\s*\(.*\)$/u', '', $removal['label']));

        return 'environ '.MeasurementCalculator::format($removal['weight'] / 1000, 1).' t de '.$label
            .' (≈ '.MeasurementCalculator::format($removal['volume'], 1).' m³, '.$removal['big_bags'].' big bag'.($removal['big_bags'] > 1 ? 's' : '')
            .' ou '.$removal['skips'].' benne'.($removal['skips'] > 1 ? 's' : '').' de 8 m³)'
            .($removal['kind'] === 'fibrociment' ? ', en filière amiante si les plaques en contiennent (repérage avant travaux)' : '');
    }

    /** @return array<string, mixed> */
    private function line(string $title, ?string $description, float $quantity, ?string $unit, int $price, int $vatRate, ?int $catalogId, bool $optional = false): array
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
            'is_optional' => $optional,
            'is_offered' => false,
            'catalog_item_id' => $catalogId,
        ];
    }

    /**
     * Résumé du métré pour les notes internes du devis (avec le coût d'achat si renseigné).
     *
     * @param  array<string, mixed>  $result
     */
    private function summary(Measurement $measurement, array $result): string
    {
        $totals = collect($result['by_surface'])->filter()->map(fn ($v, $t) => MaterialLibrary::SURFACE_TOTALS[$t].' '.MeasurementCalculator::format($v).' m²')
            ->merge(collect($result['by_length'])->filter()->map(fn ($v, $t) => MaterialLibrary::LENGTH_TYPES[$t].' '.MeasurementCalculator::format($v).' ml'));
        $lines = ['Métré « '.$measurement->title.' » : '.$totals->implode(' · ')];
        foreach ($result['materials'] as $m) {
            $lines[] = '- '.$m['name'].($m['option'] ? ' (option)' : '').' : '.MeasurementCalculator::format($m['quantity']).' '.$m['unit']
                .(($packs = MeasurementQuote::packText($m)) !== null ? ' ('.$packs.')' : '').' — '.$m['detail']
                .($m['cost'] ? ' — achat '.Money::format($m['cost']).' '.MaterialLibrary::priceTax() : '');
        }
        if ($result['cost'] > 0) {
            $lines[] = 'Coût d\'achat des matériaux (hors options) : '.Money::format($result['cost']).' '.MaterialLibrary::priceTax();
        }
        if ($result['time']['hours'] > 0) {
            $lines[] = 'Temps estimé : '.MeasurementCalculator::format($result['time']['hours']).' h ('.$this->duration($result['time']).')';
        }

        return Str::limit(implode("\n", $lines), 5000, '');
    }

    /**
     * Matériaux à commander : hors options, quantités utiles uniquement.
     *
     * @param  array<string, mixed>  $result
     * @return list<array<string, mixed>>
     */
    private function orderMaterials(array $result): array
    {
        return array_values(array_filter($result['materials'], fn ($m) => ! $m['option'] && $m['quantity'] > 0));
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
            $lines[] = '- '.$m['name'].' : '.$this->orderQuantity($m);
        }

        return str_replace("\u{202F}", ' ', implode("\n", $lines));
    }

    /** « 7 × longueur de 4 m (27,72 ml) », « 26 plaques de 5,25 m », « 1 456 u ». */
    public static function orderQuantity(array $m): string
    {
        if ($m['sheets']) {
            return implode(' + ', array_map(fn ($s) => $s['count'].' plaque'.($s['count'] > 1 ? 's' : '').' de '.MeasurementCalculator::format($s['length']).' m', $m['sheets']))
                .' ('.MeasurementCalculator::format($m['quantity']).' m²)';
        }

        $packs = MeasurementQuote::packText($m);

        return $packs !== null
            ? $packs.' ('.MeasurementCalculator::format($m['quantity']).' '.$m['unit'].')'
            : MeasurementCalculator::format($m['quantity']).' '.$m['unit'];
    }

    /** @return Collection<int, CatalogItem> */
    private function catalog(): Collection
    {
        return CatalogItem::query()->active()->orderBy('name')->get(['id', 'name', 'description', 'unit', 'unit_price', 'vat_rate']);
    }

    /** Formulaire : micro (dictée), position (vue aérienne) et Bluetooth (télémètre) autorisés sur cette page seulement. */
    private function form(Measurement $measurement): Response
    {
        return response()->view('measurements.form', [
            'measurement' => $measurement,
            'clients' => Client::query()->with('worksites:id,client_id,label,address,postal_code,city')->alphabetical()->get(),
            // Matériaux proposés, et ceux déjà cochés dans ce métré même s'ils ont été retirés depuis (gardés à l'enregistrement).
            'materials' => $this->library->enabled() + array_intersect_key($this->library->all(), array_flip(array_column(array_filter((array) ($measurement->data['materials'] ?? []), 'is_array'), 'key'))),
            'library' => $this->library->all(),
            'calcConfig' => $this->library->calcConfig(),
            'difficulty' => $this->library->difficulty(),
            'removal' => $this->library->removal(),
            'catalog' => $this->catalog(),
            'result' => $this->calculator->calculate($measurement->data ?? []),
        ])->header('Permissions-Policy', 'geolocation=(self), microphone=(self), bluetooth=(self), payment=()');
    }

    private function fill(Measurement $measurement, Request $request): void
    {
        $request->validate([
            'aerial_images' => ['nullable', 'array', 'max:5'],
            'aerial_images.*.data' => ['nullable', 'string', 'max:9000000'],
            'aerial_images.*.caption' => ['nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'client_id' => ['nullable', Rule::exists('clients', 'id')],
            'worksite_id' => ['nullable', Rule::exists('worksites', 'id')->where('client_id', $request->input('client_id'))],
        ], ['title.required' => 'Donnez un nom au métré (ex. Maison Dupont, toiture et pignons).']);

        $data = $this->data($request);
        // Prix d'achat des matériaux ajoutés : réservé au gérant, gardé quand un autre compte modifie le métré.
        if (! $request->user()->isAdmin()) {
            $previous = collect((array) ($measurement->data['extras'] ?? []))->filter(fn ($row) => is_array($row))
                ->keyBy(fn ($row) => mb_strtolower(trim((string) ($row['name'] ?? ''))));
            $data['extras'] = array_map(fn ($row) => ['cost' => (string) ($previous[mb_strtolower($row['name'])]['cost'] ?? '')] + $row, $data['extras']);
        }
        // « Garder dans mes matériaux » (gérant) : le matériau ajouté au métré devient un de vos matériaux
        // (quantité fixe par chantier, à régler ensuite dans Réglages → Matériaux), coché dans ce métré.
        $this->kept = [];
        foreach ($data['extras'] as $i => $row) {
            if ($row['keep'] === '1' && $request->user()->isAdmin()) {
                $key = $this->library->addCustom([
                    'name' => Str::limit($row['name'], 120, ''),
                    'category' => 'divers',
                    'rule' => 'fixed',
                    'per' => MeasurementCalculator::number($row['qty']) ?: 1.0,
                    'unit' => $row['unit'],
                    'cost' => (int) round(MeasurementCalculator::number($row['cost']) * 100) ?: null,
                    'price' => (int) round(MeasurementCalculator::number($row['price']) * 100) ?: null,
                ]);
                $data['materials'][] = ['key' => $key, 'coats' => '', 'option' => $row['option']];
                $this->kept[] = $row['name'];
                unset($data['extras'][$i]);
            }
        }
        $data['extras'] = array_values(array_map(fn ($row) => ['keep' => ''] + $row, $data['extras']));
        // Maison en 3D : un ancien formulaire (hors ligne) ne l'envoie pas, elle reste alors celle du métré.
        if (! $request->has('house') && ! empty($measurement->data['house'])) {
            $data['house'] = $measurement->data['house'];
        }
        // Quantités réelles (page du métré), images de la vue aérienne, correction d'un ancien modèle : gardées.
        foreach (['actuals', 'aerial_photos', 'copied_from', 'roof_fix'] as $kept) {
            if (! empty($measurement->data[$kept])) {
                $data[$kept] = $measurement->data[$kept];
            }
        }

        $measurement->fill([
            'title' => trim((string) $request->input('title')),
            'client_id' => $request->input('client_id') ?: null,
            'worksite_id' => $request->input('client_id') ? ($request->input('worksite_id') ?: null) : null,
            'data' => $data,
        ]);
    }

    /**
     * Saisies du formulaire, nettoyées (textes courts, listes bornées).
     *
     * @return array<string, mixed>
     */
    private function data(Request $request): array
    {
        $text = fn ($value, int $max = 120) => Str::limit(trim((string) (is_scalar($value) ? $value : '')), $max, '');
        $clean = fn ($rows, array $keys, int $max) => collect(is_array($rows) ? $rows : [])->take($max)
            ->map(fn ($row) => collect($keys)->mapWithKeys(fn ($k) => [$k => $text(is_array($row) ? ($row[$k] ?? '') : '')])->all())
            ->values()->all();

        $library = $this->library->all();
        $known = array_keys($library);
        $kind = (string) $request->input('removal.kind', '');

        return [
            'margin' => $text($request->input('margin', '0'), 12),
            'surfaces' => $clean($request->input('surfaces'), ['type', 'shape', 'label', 'a', 'b', 'h', 'h2', 'slope', 'slope_unit', 'count'], 60),
            'openings' => collect($clean($request->input('openings'), ['kind', 'label', 'w', 'h', 'count', 'surface'], 60))
                ->map(fn ($o) => ['kind' => array_key_exists($o['kind'], MaterialLibrary::OPENING_KINDS) ? $o['kind'] : ''] + $o)->all(),
            'lengths' => $clean($request->input('lengths'), ['type', 'label', 'length', 'count'], 60),
            'counts' => collect(MaterialLibrary::COUNT_INPUTS)->mapWithKeys(fn ($k) => [$k => $text($request->input("counts.$k", ''), 12)])->all(),
            'scaffolds' => $clean($request->input('scaffolds'), ['label', 'length', 'height', 'count'], 20),
            'removal' => ['kind' => array_key_exists($kind, MaterialLibrary::REMOVAL) ? $kind : '', 'kg' => $text($request->input('removal.kg', ''), 12)],
            'services' => $clean($request->input('services'), ['catalog_item_id', 'basis', 'qty', 'hours', 'option'], 30),
            // Matériaux ajoutés au métré (pas dans la liste).
            'extras' => collect($clean($request->input('extras'), ['name', 'qty', 'unit', 'cost', 'price', 'option', 'keep'], 30))
                ->filter(fn ($row) => $row['name'] !== '')
                ->map(fn ($row) => ['unit' => array_key_exists($row['unit'], MaterialLibrary::UNITS) ? $row['unit'] : 'u', 'option' => $row['option'] !== '' ? '1' : '', 'keep' => $row['keep'] !== '' ? '1' : ''] + $row)
                ->values()->all(),
            'team' => $text($request->input('team', ''), 12),
            'day_hours' => $text($request->input('day_hours', ''), 12),
            // Difficulté du chantier : temps de main d'œuvre majoré (réglages).
            'difficulty' => collect(array_keys(MaterialLibrary::DIFFICULTY))->mapWithKeys(fn ($k) => [$k => $request->boolean("difficulty.$k") ? '1' : ''])->all(),
            'materials' => collect((array) $request->input('materials', []))
                ->filter(fn ($m) => is_array($m) && ! empty($m['on']) && in_array($m['key'] ?? '', $known, true))
                ->map(fn ($m) => ['key' => $m['key'], 'coats' => $text($m['coats'] ?? '', 12), 'option' => ! empty($m['option']) ? '1' : '']
                    // Quantité saisie à la place du calcul (vide = calcul).
                    + ($text($m['qty'] ?? '', 12) !== '' ? ['qty' => $text($m['qty'], 12)] : [])
                    // Fixation des tuiles : règle choisie (partie courante), seulement pour ce matériau.
                    + (($library[$m['key']]['follow'] ?? null) === 'fixing' && ($m['fixing'] ?? '') !== '' && array_key_exists((string) $m['fixing'], MaterialLibrary::FIXING) ? ['fixing' => (string) $m['fixing']] : []))
                ->values()->all(),
            // Dimensions de la maison pour la 3D (modèle de toiture, mesure automatique ou saisie dans la 3D).
            'house' => self::house($request->input('house')),
        ];
    }

    /**
     * Maison en 3D (page du métré) : les dimensions saisies dans la 3D sont gardées avec le métré,
     * sans toucher à ses lignes.
     */
    public function saveHouse(Request $request, Measurement $measurement): JsonResponse
    {
        $house = self::house($request->input('house'));
        abort_if($house === null || empty($house['kind']), 422, 'Dimensions de la maison incomplètes.');
        $data = $measurement->data;
        $data['house'] = $house;
        $measurement->data = $data;
        $measurement->save();

        return response()->json(['house' => $house]);
    }

    /**
     * Dimensions de la maison, nettoyées : forme connue, nombres bornés (mètres, degrés), lucarnes.
     *
     * @return array<string, mixed>|null
     */
    public static function house(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (! is_array($value)) {
            return null;
        }
        $n = fn (mixed $v, float $max) => is_numeric($v) ? max(0.0, min($max, round((float) $v, 3))) : 0.0;
        $unit = fn (mixed $v) => in_array($v, ['deg', 'pct', 'rise'], true) ? $v : 'deg';
        $house = [];
        if (in_array($value['kind'] ?? null, ['gable2', 'hip3', 'hip4', 'shed', 'lshape', 'mansard', 'flat'], true)) {
            $house = [
                'kind' => $value['kind'],
                'length' => $n($value['length'] ?? 0, 200), 'width' => $n($value['width'] ?? 0, 200),
                'overhang' => $n($value['overhang'] ?? 0, 3), 'wallHeight' => $n($value['wallHeight'] ?? 0, 40),
                'slope' => $n($value['slope'] ?? 0, 400), 'slopeUnit' => $unit($value['slopeUnit'] ?? 'deg'),
                'wingLength' => $n($value['wingLength'] ?? 0, 200), 'wingWidth' => $n($value['wingWidth'] ?? 0, 200),
                'brisisSlope' => $n($value['brisisSlope'] ?? 0, 89), 'brisisHeight' => $n($value['brisisHeight'] ?? 0, 20),
                'source' => in_array($value['source'] ?? null, ['modele', 'auto', 'saisie'], true) ? $value['source'] : 'saisie',
            ];
            if (! empty($value['approx'])) {
                $house['approx'] = true;
            }
        }
        // Lucarnes : jusqu'à 4 groupes (sorte, pan, nombre, dimensions). L'ancien format (un seul groupe) est
        // accepté ; une liste vide est gardée (lucarnes retirées dans la 3D).
        $dormers = $value['dormers'] ?? null;
        if (is_array($dormers)) {
            $groups = array_is_list($dormers) ? $dormers : [$dormers];
            $house['dormers'] = array_values(array_map(fn (array $g) => [
                'type' => in_array($g['type'] ?? null, ['gable', 'hip', 'shed', 'reverse'], true) ? $g['type'] : 'gable',
                'side' => ($g['side'] ?? null) === 'back' ? 'back' : 'front',
                'count' => min(6, (int) $g['count']),
                'width' => $n($g['width'] ?? 0, 10), 'depth' => $n($g['depth'] ?? 0, 20),
                'frontHeight' => $n($g['frontHeight'] ?? 0, 6),
                'slope' => $n($g['slope'] ?? 0, 400), 'slopeUnit' => $unit($g['slopeUnit'] ?? 'deg'),
            ], array_slice(array_filter($groups, fn ($g) => is_array($g) && (int) ($g['count'] ?? 0) > 0), 0, 4)));
        }

        return $house ?: null;
    }
}
