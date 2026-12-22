<?php

namespace App\Services;

use App\Models\CatalogItem;
use App\Models\MaintenanceReminder;
use App\Models\Measurement;
use App\Support\MaterialLibrary;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prestations enregistrées plusieurs fois dans la bibliothèque (même nom, ou presque : articles, pluriels, accents,
 * une petite faute). Fusionner garde celle choisie et supprime les autres ; ce qui les utilisait passe à celle gardée
 * (lignes de devis et factures, rappels d'entretien, matériaux et métrés). Le texte des devis et factures ne change pas.
 */
class CatalogDuplicates
{
    /** Réglage : groupes marqués « ce ne sont pas des doublons » (listes d'identifiants). */
    public const DISTINCT = 'catalog.not_duplicates';

    /** Réglages du métré qui relient un matériau à une prestation. */
    private const MATERIAL_SETTINGS = ['metre.materials', MaterialLibrary::CUSTOM_SETTING];

    public function __construct(private Settings $settings) {}

    /**
     * Groupes de doublons, chacun de la plus utilisée à la moins utilisée (à égalité, la plus ancienne) : celle à
     * garder par défaut d'abord.
     *
     * @return list<array{key: string, items: Collection<int, CatalogItem>, uses: array<int, int>}>
     */
    public function groups(): array
    {
        $groups = $this->clusters(CatalogItem::query()->with('category')->orderBy('id')->get());
        if (! $groups) {
            return [];
        }
        $ids = array_merge(...array_map(fn (Collection $g) => $g->pluck('id')->all(), $groups));
        $uses = DB::table('document_lines')->whereIn('catalog_item_id', $ids)
            ->selectRaw('catalog_item_id, count(*) as n')->groupBy('catalog_item_id')->pluck('n', 'catalog_item_id')
            ->map(fn ($n) => (int) $n)->all();

        return array_map(function (Collection $group) use ($uses) {
            $items = $group->sortBy(fn (CatalogItem $item) => [-($uses[$item->id] ?? 0), $item->id])->values();

            return [
                'key' => self::key($items),
                'items' => $items,
                'uses' => $items->mapWithKeys(fn (CatalogItem $item) => [$item->id => $uses[$item->id] ?? 0])->all(),
            ];
        }, $groups);
    }

    /** Nombre de groupes de doublons (lien « Doublons » de la bibliothèque). */
    public function count(): int
    {
        return count($this->clusters(CatalogItem::query()->orderBy('id')->get(['id', 'name'])));
    }

    /**
     * Applique les choix de la page : pour chaque groupe, l'identifiant à garder (les autres sont supprimés) ou
     * « distinct » (ce ne sont pas des doublons : le groupe n'est plus proposé).
     *
     * @param  array<string, string>  $choices  clé du groupe → identifiant gardé ou « distinct »
     * @return array{merged: int, deleted: int, distinct: int}
     */
    public function apply(array $choices): array
    {
        $done = ['merged' => 0, 'deleted' => 0, 'distinct' => 0];
        foreach ($this->groups() as $group) {
            $choice = (string) ($choices[$group['key']] ?? '');
            if ($choice === 'distinct') {
                $this->markDistinct($group['items']->pluck('id')->all());
                $done['distinct']++;

                continue;
            }
            $keep = $group['items']->firstWhere('id', (int) $choice);
            if ($choice === '' || ! $keep) {
                continue;
            }
            $done['deleted'] += $this->merge($keep, $group['items']->reject(fn (CatalogItem $item) => $item->id === $keep->id));
            $done['merged']++;
        }

        return $done;
    }

    /**
     * Garde $keep et supprime $others : ce qui utilisait les autres passe à $keep.
     *
     * @param  Collection<int, CatalogItem>  $others
     */
    public function merge(CatalogItem $keep, Collection $others): int
    {
        $ids = $others->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! $ids) {
            return 0;
        }

        DB::transaction(function () use ($keep, $others, $ids) {
            // Lignes de devis et factures : seul le lien change (sans toucher aux documents ni à leurs dates).
            DB::table('document_lines')->whereIn('catalog_item_id', $ids)->update(['catalog_item_id' => $keep->id]);

            // Rappels d'entretien : un seul par facture et par prestation (sinon le rappel reste, sans lien).
            MaintenanceReminder::query()->whereIn('catalog_item_id', $ids)->get()->each(function (MaintenanceReminder $reminder) use ($keep) {
                $taken = MaintenanceReminder::query()->where('invoice_id', $reminder->invoice_id)->where('catalog_item_id', $keep->id)->exists();
                if (! $taken) {
                    DB::table('maintenance_reminders')->where('id', $reminder->id)->update(['catalog_item_id' => $keep->id]);
                }
            });

            // Matériaux du métré reliés à une prestation (réglages).
            foreach (self::MATERIAL_SETTINGS as $setting) {
                $value = $this->settings->get($setting);
                if (is_array($value) && ($new = self::relink($value, $ids, $keep->id)) !== $value) {
                    $this->settings->set([$setting => $new]);
                }
            }

            // Métrés enregistrés (prestations choisies), sans changer leur date.
            Measurement::query()->where('data', 'like', '%catalog_item_id%')->orderBy('id')->each(function (Measurement $measurement) use ($ids, $keep) {
                $data = (array) $measurement->data;
                if (($new = self::relink($data, $ids, $keep->id)) !== $data) {
                    $measurement->timestamps = false;
                    $measurement->data = $new;
                    $measurement->saveQuietly();
                }
            });

            $others->each(fn (CatalogItem $item) => $item->delete());
        });

        ActivityLogger::log('catalog.merged', 'Doublons supprimés : « '.$keep->name.' » gardée, '.$others->pluck('name')->map(fn ($n) => '« '.$n.' »')->implode(', ').' supprimée'.(count($ids) > 1 ? 's' : ''), $keep);

        return count($ids);
    }

    /** Ce ne sont pas des doublons : le groupe n'est plus proposé (tant qu'aucune prestation proche ne s'y ajoute). */
    public function markDistinct(array $ids): void
    {
        $distinct = (array) $this->settings->get(self::DISTINCT, []);
        $distinct[] = array_values(array_map('intval', $ids));
        $this->settings->set([self::DISTINCT => array_values($distinct)]);
    }

    /**
     * Prestations regroupées par nom proche (groupes de 2 ou plus, hors groupes marqués distincts).
     *
     * @param  Collection<int, CatalogItem>  $items
     * @return list<Collection<int, CatalogItem>>
     */
    private function clusters(Collection $items): array
    {
        $byKey = $items->toBase()->groupBy(fn (CatalogItem $item) => CatalogHarvest::looseKey($item->name))->except(['']);
        $distinct = array_map(fn ($ids) => array_map('intval', (array) $ids), (array) $this->settings->get(self::DISTINCT, []));
        $groups = [];
        foreach (CatalogHarvest::cluster(array_map('strval', $byKey->keys()->all())) as $keys) {
            $group = collect($keys)->flatMap(fn ($key) => $byKey[$key])->sortBy('id')->values();
            if ($group->count() < 2) {
                continue;
            }
            $ids = $group->pluck('id')->all();
            foreach ($distinct as $known) {
                if (! array_diff($ids, $known)) {
                    continue 2;
                }
            }
            $groups[] = $group;
        }

        return $groups;
    }

    /** Clé d'un groupe : ses identifiants, du plus petit au plus grand. */
    private static function key(Collection $items): string
    {
        return $items->pluck('id')->sort()->implode('-');
    }

    /** Remplace, à toute profondeur, les liens « catalog_item_id » vers $ids par $keep (même type : texte ou nombre). */
    private static function relink(array $value, array $ids, int $keep): array
    {
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::relink($v, $ids, $keep);
            } elseif ($k === 'catalog_item_id' && $v !== null && $v !== '' && in_array((int) $v, $ids, true)) {
                $value[$k] = is_string($v) ? (string) $keep : $keep;
            }
        }

        return $value;
    }
}
