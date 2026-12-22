<?php

namespace App\Http\Controllers;

use App\Models\CatalogCategory;
use App\Models\CatalogItem;
use App\Models\Unit;
use App\Models\VatRate;
use App\Services\ActivityLogger;
use App\Services\CatalogDuplicates;
use App\Services\CatalogHarvest;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Illuminate\View\View;

/** Bibliothèque de prestations réutilisables. */
class CatalogController extends Controller
{
    public function index(Request $request): View
    {
        $q = mb_substr(trim((string) $request->query('q')), 0, 100);

        $items = CatalogItem::query()
            ->with('category')
            ->when($q !== '', fn ($query) => $query->search($q))
            ->orderBy('is_active', 'desc')
            ->orderBy('position')
            ->get()
            ->groupBy(fn (CatalogItem $item) => $item->category?->name ?? 'Sans catégorie');

        $order = CatalogCategory::query()->ordered()->pluck('name')->push('Sans catégorie');
        $items = $items->sortBy(fn ($group, $name) => $order->search($name));

        return view('catalog.index', [
            'groups' => $items, 'q' => $q,
            'categories' => CatalogCategory::query()->ordered()->withCount('items')->get(),
            'duplicates' => $request->user()?->canOpen('catalog.duplicates') ? app(CatalogDuplicates::class)->count() : 0,
        ]);
    }

    public function create(): View
    {
        return view('catalog.form', $this->formData(new CatalogItem(['unit' => 'forfait', 'is_active' => true])));
    }

    public function store(Request $request): RedirectResponse
    {
        $item = CatalogItem::query()->create($this->validated($request) + ['position' => (int) CatalogItem::query()->max('position') + 1]);
        ActivityLogger::log('catalog.created', "Prestation ajoutée : {$item->name}", $item);

        return redirect()->route('catalog.index')->with('status', 'Prestation ajoutée.');
    }

    public function edit(CatalogItem $item): View
    {
        return view('catalog.form', $this->formData($item));
    }

    public function update(Request $request, CatalogItem $item): RedirectResponse
    {
        $item->update($this->validated($request));
        ActivityLogger::log('catalog.updated', "Prestation modifiée : {$item->name}", $item);

        return redirect()->route('catalog.index')->with('status', 'Prestation enregistrée.');
    }

    public function destroy(CatalogItem $item): RedirectResponse
    {
        // Les devis gardent leur propre copie des lignes : supprimer ici ne change rien aux devis existants.
        $item->delete();
        ActivityLogger::log('catalog.deleted', "Prestation supprimée : {$item->name}");

        return redirect()->route('catalog.index')->with('status', 'Prestation supprimée.');
    }

    /** Prestations trouvées dans vos devis (application et anciens devis Wix) et absentes de la bibliothèque. */
    public function harvest(CatalogHarvest $harvest): View
    {
        return view('catalog.harvest', $harvest->suggestions() + [
            'categories' => CatalogCategory::query()->ordered()->pluck('name', 'id'),
            'units' => Unit::query()->ordered()->pluck('label', 'code'),
            'vatRates' => VatRate::query()->where('is_active', true)->ordered()->pluck('label', 'rate'),
        ]);
    }

    /**
     * Ajoute les prestations cochées (recalculées ici), avec le nom, la description, la catégorie et la TVA modifiés
     * sur la page ; le prix et l'unité restent ceux proposés. Ce qui n'est pas envoyé garde la proposition.
     */
    public function harvestStore(Request $request, CatalogHarvest $harvest): RedirectResponse
    {
        $data = $request->validate([
            'take' => ['required', 'array', 'max:500'],
            'take.*' => ['string', 'max:200'],
            'items' => ['nullable', 'array', 'max:500'],
            'items.*' => ['array'],
            'items.*.name' => ['sometimes', 'required', 'string', 'max:200'],
            'items.*.description' => ['nullable', 'string', 'max:5000'],
            'items.*.category_id' => ['nullable', 'integer', 'exists:catalog_categories,id'],
            'items.*.vat_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ], [
            'take.required' => 'Cochez au moins une prestation.',
            'items.*.name.required' => 'Donnez un nom à la prestation.',
        ], ['items.*.name' => 'nom', 'items.*.description' => 'description', 'items.*.category_id' => 'catégorie', 'items.*.vat_rate' => 'TVA']);

        $wanted = array_flip($data['take']);
        $edits = $data['items'] ?? [];
        $library = $harvest->library();
        $position = (int) CatalogItem::query()->max('position');
        $added = $skipped = 0;
        $renamed = [];
        // Seulement les PDF Wix déjà lus pour la page affichée (pas de nouvelle lecture à l'envoi).
        foreach ($harvest->suggestions(0)['suggestions'] as $suggestion) {
            if (! isset($wanted[$suggestion['key']])) {
                continue;
            }
            $edit = $edits[$suggestion['key']] ?? [];
            $name = trim((string) ($edit['name'] ?? $suggestion['name']));
            // Nom (modifié) déjà dans la bibliothèque, même écrit autrement : pas ajoutée deux fois.
            $loose = CatalogHarvest::looseKey($name);
            if ($loose === '' || ($existing = CatalogHarvest::inLibrary([$loose], $library)) !== null) {
                // Renommée comme une prestation déjà enregistrée : c'est la même, elle n'est plus proposée.
                if ($loose !== '' && ! in_array($loose, $suggestion['keys'], true)) {
                    $renamed += array_fill_keys($suggestion['keys'], $existing);
                }
                $skipped++;

                continue;
            }
            $library[substr_count($loose, ' ')][$loose] = $name;
            if (! in_array($loose, $suggestion['keys'], true)) {
                $renamed += array_fill_keys($suggestion['keys'], $name);
            }
            $description = trim((string) (array_key_exists('description', $edit) ? $edit['description'] : $suggestion['description']));
            $category = array_key_exists('category_id', $edit) ? $edit['category_id'] : $suggestion['category_id'];
            $vat = array_key_exists('vat_rate', $edit) ? $edit['vat_rate'] : $suggestion['vat_rate'];
            CatalogItem::query()->create([
                'category_id' => $category === null || $category === '' ? null : (int) $category,
                'name' => $name,
                'description' => $description !== '' ? $description : null,
                'unit' => $suggestion['unit'],
                'unit_price' => $suggestion['unit_price'],
                'vat_rate' => $vat === null || $vat === '' ? null : (int) $vat,
                'is_active' => true,
                'position' => ++$position,
            ]);
            $added++;
        }
        $harvest->rememberAdded($renamed);
        if ($added) {
            ActivityLogger::log('catalog.created', $added.' prestation(s) ajoutée(s) depuis les devis');
        }

        $status = match (true) {
            $added > 1 => $added.' prestations ajoutées à la bibliothèque.',
            $added === 1 => '1 prestation ajoutée à la bibliothèque.',
            default => 'Aucune prestation ajoutée (déjà dans la bibliothèque).',
        };
        if ($added && $skipped) {
            $status .= ' '.($skipped > 1 ? $skipped.' autres étaient déjà dans la bibliothèque (même nom ou nom proche).' : '1 autre était déjà dans la bibliothèque (même nom ou nom proche).');
        }

        return redirect()->route('catalog.index')->with('status', $status);
    }

    /** Retire une prestation de la liste pour de bon (elle peut y être remise) ; les cases cochées restent cochées. */
    public function harvestDismiss(Request $request, CatalogHarvest $harvest): RedirectResponse
    {
        $key = (string) $request->validate(['dismiss' => ['required', 'string', 'max:200']])['dismiss'];
        $found = collect($harvest->suggestions(0)['suggestions'])->firstWhere('key', $key);
        if ($found) {
            $harvest->ignore($found['keys']);
            ActivityLogger::log('catalog.harvest', "Retirée de « Ajouter depuis mes devis » : {$found['name']}");
        }

        return redirect()->route('catalog.harvest')
            ->withInput($request->except(['_token', 'dismiss']))
            ->with('status', $found ? "« {$found['name']} » est retirée de la liste : elle ne sera plus proposée." : 'Cette prestation n\'est plus dans la liste.');
    }

    /** Remet dans la liste une prestation retirée. */
    public function harvestRestore(Request $request, CatalogHarvest $harvest): RedirectResponse
    {
        $key = (string) $request->validate(['restore' => ['required', 'string', 'max:200']])['restore'];
        $found = collect($harvest->suggestions(0)['dismissed'])->firstWhere('key', $key);
        $harvest->restore($found['keys'] ?? [$key]);
        if ($found) {
            ActivityLogger::log('catalog.harvest', "Remise dans « Ajouter depuis mes devis » : {$found['name']}");
        }

        return redirect()->route('catalog.harvest')->with('status', $found ? "« {$found['name']} » est de nouveau proposée." : 'Prestation remise dans la liste.');
    }

    /** Prestations enregistrées plusieurs fois (nom identique ou proche) : choisir celle à garder. */
    public function duplicates(CatalogDuplicates $duplicates): View
    {
        return view('catalog.duplicates', [
            'groups' => $duplicates->groups(),
            'units' => Unit::query()->ordered()->pluck('label', 'code'),
            'vatRates' => VatRate::query()->ordered()->pluck('label', 'rate'),
        ]);
    }

    /** Garde la prestation choisie de chaque groupe et supprime les autres (ou note « ce ne sont pas des doublons »). */
    public function duplicatesMerge(Request $request, CatalogDuplicates $duplicates): RedirectResponse
    {
        $data = $request->validate([
            'keep' => ['required', 'array', 'max:500'],
            'keep.*' => ['nullable', 'string', 'max:20'],
        ], ['keep.required' => 'Choisissez la prestation à garder.']);

        $done = $duplicates->apply(array_filter($data['keep'], fn ($v) => $v !== null));
        $parts = [];
        if ($done['deleted']) {
            $parts[] = ($done['deleted'] > 1 ? $done['deleted'].' doublons supprimés' : '1 doublon supprimé').' : vos devis et factures ne changent pas.';
        }
        if ($done['distinct']) {
            $parts[] = $done['distinct'] > 1 ? $done['distinct'].' groupes gardés tels quels (pas des doublons).' : '1 groupe gardé tel quel (pas des doublons).';
        }

        return redirect()->route($duplicates->count() ? 'catalog.duplicates' : 'catalog.index')
            ->with('status', $parts ? implode(' ', $parts) : 'Rien n\'a changé.');
    }

    public function storeCategory(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80', 'unique:catalog_categories,name']]);
        CatalogCategory::query()->create($data + ['position' => (int) CatalogCategory::query()->max('position') + 1]);

        return back()->with('status', 'Catégorie ajoutée.');
    }

    public function updateCategory(Request $request, CatalogCategory $category): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:80', Rule::unique('catalog_categories', 'name')->ignore($category)]]);
        $category->update($data);
        $category->items->each->save(); // met à jour l'index de recherche

        return back()->with('status', 'Catégorie renommée.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'category_id' => ['nullable', 'integer', 'exists:catalog_categories,id'],
            'description' => ['nullable', 'string', 'max:5000'],
            'unit' => ['required', 'string', 'max:20'],
            'unit_price' => ['nullable', 'string', 'max:20'],
            'vat_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'maintenance_months' => ['nullable', 'integer', 'min:1', 'max:240'],
        ], [], ['name' => 'nom', 'unit' => 'unité', 'unit_price' => 'prix', 'maintenance_months' => 'délai d\'entretien']);

        validator($data, [])->after(function (Validator $validator) use ($data) {
            if (($data['unit_price'] ?? '') !== '' && Money::parse($data['unit_price']) === null) {
                $validator->errors()->add('unit_price', 'Prix invalide (ex. 8 ou 8,50).');
            }
        })->validate();

        $data['unit_price'] = ($data['unit_price'] ?? '') === '' ? 0 : Money::parse($data['unit_price']);
        $data['vat_rate'] = ($data['vat_rate'] ?? '') === '' ? null : (int) $data['vat_rate'];
        $data['maintenance_months'] = ($data['maintenance_months'] ?? '') === '' ? null : (int) $data['maintenance_months'];
        $data['is_active'] = $request->boolean('is_active');

        return $data;
    }

    /** @return array<string, mixed> */
    private function formData(CatalogItem $item): array
    {
        return [
            'item' => $item,
            'categories' => CatalogCategory::query()->ordered()->pluck('name', 'id'),
            'units' => Unit::query()->ordered()->pluck('label', 'code'),
            'vatRates' => VatRate::query()->where('is_active', true)->ordered()->get(),
        ];
    }
}
