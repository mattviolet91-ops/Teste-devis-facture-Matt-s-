<?php

namespace App\Services;

use App\Models\CatalogCategory;
use App\Models\CatalogItem;
use App\Models\DocumentLine;
use App\Models\Quote;
use App\Models\WixArchive;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\Search;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Prestations de vos devis absentes de la bibliothèque : les lignes des devis de l'application et celles des anciens
 * devis Wix (lues dans leur PDF archivé), regroupées par nom. Pour chacune : le prix le plus souvent pratiqué (à
 * égalité, le plus récent), l'unité la plus fréquente, la description la plus récente, le nombre de devis.
 * Lecture seule : rien n'est modifié dans les devis, la bibliothèque ou les archives.
 */
class CatalogHarvest
{
    /** Temps de lecture des PDF Wix par passage (secondes) : la suite au passage suivant (chaque PDF lu est gardé). */
    public const WIX_SECONDS = 12.0;

    /**
     * @return array{suggestions: list<array<string, mixed>>, wix_read: int, wix_total: int, quotes: int}
     */
    public function suggestions(float $wixSeconds = self::WIX_SECONDS): array
    {
        $known = CatalogItem::query()->pluck('name')->mapWithKeys(fn ($name) => [self::key($name) => true]);
        $lines = $this->quoteLines();
        [$wixLines, $read, $total] = $this->wixLines($wixSeconds);

        $groups = [];
        foreach (array_merge($lines, $wixLines) as $line) {
            $key = self::key($line['title']);
            if ($key === '' || mb_strlen($key) < 3 || isset($known[$key])) {
                continue;
            }
            $groups[$key][] = $line;
        }

        $categories = $this->categoryWords();
        $suggestions = [];
        foreach ($groups as $key => $group) {
            $suggestions[] = $this->suggestion($key, $group, $categories);
        }
        usort($suggestions, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

        return [
            'suggestions' => $suggestions,
            'wix_read' => $read,
            'wix_total' => $total,
            'quotes' => count(array_unique(array_column($lines, 'document'))),
        ];
    }

    /** Clé de regroupement : « Démoussage  toiture ! » → « demoussage toiture ». */
    public static function key(?string $name): string
    {
        $value = Search::normalize($name);
        $value = preg_replace('/[^a-z0-9²]+/u', ' ', $value);

        return trim(preg_replace('/\s+/', ' ', (string) $value));
    }

    /**
     * Lignes de prestation des devis de l'application (devis supprimés exceptés).
     *
     * @return list<array<string, mixed>>
     */
    private function quoteLines(): array
    {
        $quotes = Quote::query()->get(['id', 'number', 'issue_date', 'created_at'])->keyBy('id');
        $out = [];
        DocumentLine::query()
            ->where('document_type', Quote::class)
            ->whereIn('document_id', $quotes->keys())
            ->where('type', 'item')
            ->where('unit_price', '>=', 0)
            ->orderBy('id')
            ->each(function (DocumentLine $line) use ($quotes, &$out) {
                $quote = $quotes[$line->document_id] ?? null;
                if (! $quote || trim((string) $line->title) === '') {
                    return;
                }
                $out[] = [
                    'title' => trim((string) $line->title),
                    'description' => trim((string) $line->description),
                    'unit' => $line->unit ?: null,
                    'unit_price' => (int) $line->unit_price,
                    'vat_rate' => $line->vat_rate,
                    'date' => ($quote->issue_date ?? $quote->created_at)?->toDateString() ?? '',
                    'source' => 'app',
                    'document' => 'q'.$quote->id,
                    'label' => 'Devis '.($quote->number ?: 'brouillon'),
                ];
            });

        return $out;
    }

    /**
     * Lignes des anciens devis Wix archivés, lues dans leur PDF (gardées une fois lues) ; s'arrête au bout du temps
     * donné, la suite au passage suivant.
     *
     * @return array{0: list<array<string, mixed>>, 1: int, 2: int} lignes, PDF lus, PDF en tout
     */
    private function wixLines(float $seconds): array
    {
        $archives = WixArchive::query()->where('kind', 'devis')->orderByDesc('issue_date')->get(['id', 'number', 'issue_date', 'path', 'updated_at']);
        $start = microtime(true);
        $out = [];
        $read = 0;
        foreach ($archives as $archive) {
            $cacheKey = 'catalog-harvest:wix:v1:'.$archive->id.':'.$archive->updated_at?->timestamp;
            $items = Cache::get($cacheKey);
            if ($items === null) {
                if (microtime(true) - $start > $seconds) {
                    continue;
                }
                $items = $this->readWixPdf((string) $archive->path);
                Cache::forever($cacheKey, $items);
            }
            $read++;
            foreach ($items as $item) {
                $out[] = $item + [
                    'vat_rate' => null,
                    'date' => $archive->issue_date?->toDateString() ?? '',
                    'source' => 'wix',
                    'document' => 'w'.$archive->id,
                    'label' => 'Devis Wix '.$archive->number,
                ];
            }
        }

        return [$out, $read, $archives->count()];
    }

    /** @return list<array{title: string, description: string, unit: ?string, unit_price: int}> */
    private function readWixPdf(string $path): array
    {
        try {
            if ($path === '' || ! Storage::disk('local')->exists($path)) {
                return [];
            }

            return $this->wixItems((new Parser)->parseFile(Storage::disk('local')->path($path))->getText());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Lignes de prestation dans le texte d'un devis Wix : entre l'en-tête (numéro, dates) et le total. Une ligne finit
     * par « quantité prix € (TVA %) total € », le nom devant (sinon sur les lignes juste au-dessus) ; la description
     * suit (ou précède les montants quand le nom est seul sur sa ligne). Quantité × prix doit donner le total.
     *
     * @return list<array{title: string, description: string, unit: ?string, unit_price: int}>
     */
    public function wixItems(string $text): array
    {
        $lines = array_values(array_filter(array_map(fn ($l) => trim(preg_replace('/[ \t\x{A0}\x{202F}]+/u', ' ', $l)), preg_split('/\R/u', $text)), fn ($l) => $l !== ''));
        // Début : après le premier « Devis N° … » et ses dates (l'en-tête revient parfois en haut des pages suivantes).
        $dates = '/^(Devis|Facture)\s+N°|^Émis le|^Expire le|^Date (d\'émission|d\'échéance|de validité)/iu';
        $start = 0;
        $end = count($lines);
        foreach ($lines as $i => $line) {
            if (preg_match('/^(Devis|Facture)\s+N°/iu', $line)) {
                $start = $i + 1;
                while ($start < $end && preg_match($dates, $lines[$start])) {
                    $start++;
                }
                break;
            }
        }
        // L'en-tête peut revenir en haut d'une page : ses premières lignes (entreprise) sont ignorées partout.
        $header = array_map(fn ($l) => mb_strtolower($l), array_slice($lines, 0, min(8, $start)));
        for ($i = $start; $i < count($lines); $i++) {
            // (« Total » seul est le titre d'une colonne : le total a ses deux-points ou son montant.)
            if (preg_match('/^(Sous-total|Prix total|Total|Montant total|Remise totale|Acompte)\b.*(:|€)|^(Conditions|Signature|Bon pour accord|TVA non applicable)/iu', $lines[$i])) {
                $end = $i;
                break;
            }
        }

        $items = [];
        $pending = [];
        $current = null;
        for ($i = $start; $i < $end; $i++) {
            $line = $lines[$i];
            if (in_array(mb_strtolower($line), $header, true) || preg_match($dates, $line)
                || (preg_match('/^(Page \d+|Produit|Produits et services|Article|Désignation|Description|Quantité|Qté|Prix( unitaire)?|Montant|Taxe|TVA)\b.{0,40}$/iu', $line) && ! str_contains($line, '€'))) {
                continue;
            }
            $amounts = $this->amounts($line);
            if ($amounts === null) {
                if ($current !== null) {
                    $current['description'][] = $line;
                } else {
                    $pending[] = $line;
                }

                continue;
            }
            $title = $amounts['title'];
            if ($title === '') {
                // Nom (et description) sur les lignes au-dessus des montants : celles en attente, ou celles prises pour
                // la description de la ligne d'avant.
                $above = $pending ?: ($current['description'] ?? []);
                if ($current !== null && ! $pending) {
                    $current['description'] = [];
                }
                if ($current !== null) {
                    $items[] = $current;
                    $current = null;
                }
                $pending = [];
                $items[] = ['title' => (string) array_shift($above), 'description' => $above] + $amounts;

                continue;
            }
            if ($current !== null) {
                $items[] = $current;
            }
            $pending = [];
            $current = ['title' => $title, 'description' => []] + $amounts;
        }
        if ($current !== null) {
            $items[] = $current;
        }

        return array_values(array_filter(array_map(fn ($item) => [
            'title' => Str::limit(trim($item['title']), 200, ''),
            'description' => Str::limit(implode("\n", $item['description']), 5000, ''),
            'unit' => null,
            'unit_price' => $item['unit_price'],
            'quantity' => $item['quantity'],
        ], $items), fn ($item) => $item['title'] !== '' && $item['unit_price'] >= 0));
    }

    /**
     * « Nom 100 9,90 € 990,00 € » (ou « … 10 % … ») → nom, quantité (millièmes), prix (centimes), si quantité × prix
     * redonne le total ; null sinon.
     *
     * @return array{title: string, quantity: int, unit_price: int}|null
     */
    private function amounts(string $line): ?array
    {
        // Le total après le dernier « € » qui n'est pas le dernier caractère : avant lui, le prix (et la TVA).
        if (! preg_match('/^(.*\S)\s*€\s*(?:(\d+(?:[.,]\d+)?)\s*%\s*)?(\d[\d ]*(?:[.,]\d+)?)\s*€$/u', $line, $parts)) {
            return null;
        }
        $total = Money::parse(str_replace(' ', '', $parts[3]));
        $head = trim($parts[1]);
        // Le prix (avec ses espaces de milliers) et la quantité juste devant : la coupe où quantité × prix = total.
        $tokens = explode(' ', $head);
        for ($n = 1; $n <= 3 && $n < count($tokens); $n++) {
            $price = Money::parse(implode('', array_slice($tokens, -$n)));
            $qty = Quantity::parse($tokens[count($tokens) - $n - 1] ?? '');
            if ($price === null || $qty === null || $total === null) {
                continue;
            }
            if (abs(intdiv($qty * $price, 1000) - $total) <= max(100, (int) round($total * 0.01))) {
                return ['title' => trim(implode(' ', array_slice($tokens, 0, count($tokens) - $n - 1))), 'quantity' => $qty, 'unit_price' => $price];
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $group
     * @param  array<int, array<string, int>>  $categories  mots des prestations de chaque catégorie
     * @return array<string, mixed>
     */
    private function suggestion(string $key, array $group, array $categories): array
    {
        usort($group, fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']));
        $mode = function (array $values) {
            $values = array_values(array_filter($values, fn ($v) => $v !== null && $v !== ''));
            if (! $values) {
                return null;
            }
            $counts = array_count_values(array_map('strval', $values));
            $best = max($counts);
            // À égalité, la valeur la plus récente (le groupe est trié du plus récent au plus ancien).
            foreach ($values as $value) {
                if ($counts[(string) $value] === $best) {
                    return $value;
                }
            }

            return null;
        };

        $prices = array_column($group, 'unit_price');
        $name = $mode(array_column($group, 'title'));
        $description = '';
        foreach ($group as $line) {
            if (trim((string) $line['description']) !== '') {
                $description = (string) $line['description'];
                break;
            }
        }
        $unit = $mode(array_column($group, 'unit')) ?? $this->guessUnit($group);
        $documents = array_unique(array_column($group, 'document'));
        $labels = array_values(array_unique(array_column($group, 'label')));

        return [
            'key' => $key,
            'name' => (string) $name,
            'description' => $description,
            'unit' => (string) $unit,
            'unit_price' => (int) $mode($prices),
            'min_price' => min($prices),
            'max_price' => max($prices),
            'vat_rate' => $mode(array_column($group, 'vat_rate')),
            'count' => count($documents),
            'from_app' => count(array_filter($group, fn ($l) => $l['source'] === 'app')),
            'from_wix' => count(array_filter($group, fn ($l) => $l['source'] === 'wix')),
            'last' => (string) ($group[0]['date'] ?? ''),
            'documents' => array_slice($labels, 0, 4),
            'category_id' => $this->guessCategory($key, $categories),
        ];
    }

    /** Unité d'une prestation des anciens devis Wix (sans unité) : d'après son nom, sa description et ses quantités. */
    private function guessUnit(array $group): string
    {
        $text = Search::normalize(implode(' ', array_map(fn ($l) => $l['title'].' '.$l['description'], $group)));
        if (preg_match('/\bm2\b|m²|metre carre|metres carres/u', $text)) {
            return 'm²';
        }
        if (preg_match('/\bml\b|metre lineaire|metres lineaires/u', $text)) {
            return 'ml';
        }
        $quantities = array_filter(array_column($group, 'quantity'));

        return $quantities && max($quantities) > 1000 ? 'u' : 'forfait';
    }

    /** @return array<int, array<string, int>> mots des noms des prestations, par catégorie */
    private function categoryWords(): array
    {
        $words = [];
        CatalogItem::query()->whereNotNull('category_id')->get(['name', 'category_id'])->each(function (CatalogItem $item) use (&$words) {
            foreach (explode(' ', self::key($item->name)) as $word) {
                if (mb_strlen($word) >= 4) {
                    $words[$item->category_id][$word] = ($words[$item->category_id][$word] ?? 0) + 1;
                }
            }
        });
        foreach (CatalogCategory::query()->get(['id', 'name']) as $category) {
            foreach (explode(' ', self::key($category->name)) as $word) {
                if (mb_strlen($word) >= 4) {
                    $words[$category->id][$word] = ($words[$category->id][$word] ?? 0) + 3;
                }
            }
        }

        return $words;
    }

    /** Catégorie dont les prestations ressemblent le plus à ce nom (mots en commun), ou null. */
    private function guessCategory(string $key, array $categories): ?int
    {
        $best = null;
        $bestScore = 0;
        foreach ($categories as $id => $words) {
            $score = 0;
            foreach (explode(' ', $key) as $word) {
                $score += $words[$word] ?? 0;
            }
            if ($score > $bestScore) {
                $best = $id;
                $bestScore = $score;
            }
        }

        return $best;
    }
}
