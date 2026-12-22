<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\DocumentLine;
use App\Models\Invoice;
use App\Models\Quote;

/**
 * « Garder dans ma bibliothèque » (lignes libres d'un devis ou d'une facture) : la prestation est ajoutée à la
 * bibliothèque à l'enregistrement du document (désignation, description, unité, prix HT, TVA ; catégorie devinée),
 * puis la ligne y est reliée. Jamais en double : si la bibliothèque l'a déjà sous le même nom ou un nom proche, la
 * ligne est reliée à celle-ci. Le texte et les montants du document ne changent pas.
 */
class CatalogKeeper
{
    public function __construct(private CatalogHarvest $harvest) {}

    /**
     * @param  list<bool>  $flags  case cochée, pour chaque ligne enregistrée (dans l'ordre)
     * @return string message à afficher (vide si rien n'était coché)
     */
    public function keep(Quote|Invoice $document, array $flags): string
    {
        if (! in_array(true, $flags, true)) {
            return '';
        }

        $library = $this->harvest->library();
        $categories = null;
        $position = (int) CatalogItem::query()->max('position');
        $added = $linked = $new = [];
        foreach ($document->lines()->orderBy('position')->get()->values() as $index => $line) {
            $name = trim((string) $line->title);
            $loose = CatalogHarvest::looseKey($name);
            if (empty($flags[$index]) || $line->type !== 'item' || $line->catalog_item_id || $loose === '') {
                continue;
            }

            $known = CatalogHarvest::inLibrary([$loose], $library);
            $item = $known !== null ? ($new[$known] ?? CatalogItem::query()->where('name', $known)->orderBy('id')->first()) : null;
            if ($item) {
                $this->link($line, $item);
                // (Ajoutée juste avant par une autre ligne de ce document : rien de plus à dire.)
                if (! isset($new[$known])) {
                    $linked[] = [$name, $item->name];
                }

                continue;
            }

            $categories ??= $this->harvest->categoryWords();
            $item = CatalogItem::query()->create([
                'category_id' => $this->harvest->guessCategory($loose, $categories),
                'name' => $name,
                'description' => trim((string) $line->description) !== '' ? trim((string) $line->description) : null,
                'unit' => $line->unit ?: 'forfait',
                'unit_price' => (int) $line->unit_price,
                // Sans TVA (franchise) : le taux par défaut ; sinon celui de la ligne.
                'vat_rate' => $document->isFranchise() ? null : $line->vat_rate,
                'is_active' => true,
                'position' => ++$position,
            ]);
            $library[substr_count($loose, ' ')][$loose] = $item->name;
            $new[$item->name] = $item;
            $this->link($line, $item);
            $added[] = $name;
            ActivityLogger::log('catalog.created', 'Prestation gardée dans la bibliothèque depuis '.($document instanceof Quote ? 'un devis' : 'une facture').' : '.$name, $item);
        }

        $parts = [];
        if (count($added) === 1) {
            $parts[] = '« '.$added[0].' » gardée dans la bibliothèque.';
        } elseif ($added) {
            $parts[] = count($added).' prestations gardées dans la bibliothèque.';
        }
        if (count($linked) === 1) {
            $parts[] = $linked[0][0] === $linked[0][1]
                ? '« '.$linked[0][0].' » était déjà dans la bibliothèque : pas ajoutée deux fois.'
                : '« '.$linked[0][0].' » était déjà dans la bibliothèque (« '.$linked[0][1].' ») : pas ajoutée deux fois.';
        } elseif ($linked) {
            $parts[] = count($linked).' étaient déjà dans la bibliothèque : pas ajoutées deux fois.';
        }

        return implode(' ', $parts);
    }

    /** Relie la ligne à la prestation (seul ce lien change). */
    private function link(DocumentLine $line, CatalogItem $item): void
    {
        $line->forceFill(['catalog_item_id' => $item->id])->saveQuietly();
    }
}
