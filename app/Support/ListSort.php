<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Tri d'une liste (devis, factures) : choisi par l'adresse (?tri=montant&sens=asc) et gardé pour la session
 * (on retrouve la liste comme on l'a laissée) ; sinon le premier tri proposé. Toucher de nouveau la pastille
 * du tri en cours inverse l'ordre.
 */
final class ListSort
{
    /**
     * @param  array<string, array{label: string, dir: string, asc: string, desc: string, labels?: array<string, string>}>  $options
     *                                                                                                                                tri => libellé, sens au premier choix, ordre décrit dans chaque sens (libellé propre à chaque sens possible)
     */
    private function __construct(public readonly string $key, public readonly string $dir, public readonly array $options) {}

    /** @param  array<string, array{label: string, dir: string, asc: string, desc: string, labels?: array<string, string>}>  $options */
    public static function from(Request $request, string $list, array $options): self
    {
        $key = (string) $request->query('tri', '');
        $dir = (string) $request->query('sens', '');
        if (! isset($options[$key])) {
            $kept = (array) $request->session()->get('tri.'.$list, []);
            $key = isset($kept['key'], $options[$kept['key']]) ? (string) $kept['key'] : (string) array_key_first($options);
            $dir = (string) ($kept['dir'] ?? '');
        }
        if (! in_array($dir, ['asc', 'desc'], true)) {
            $dir = $options[$key]['dir'];
        }
        $request->session()->put('tri.'.$list, ['key' => $key, 'dir' => $dir]);

        return new self($key, $dir, $options);
    }

    /**
     * Adresse d'une pastille : le tri en cours, en sens inverse ; un autre tri, dans son sens habituel.
     *
     * @return array<string, string>
     */
    public function params(string $key): array
    {
        return $key === $this->key ? ['tri' => $key, 'sens' => $this->dir === 'asc' ? 'desc' : 'asc'] : ['tri' => $key];
    }

    /**
     * Pour garder le tri en cours (recherche, statuts).
     *
     * @return array<string, string>
     */
    public function current(): array
    {
        return ['tri' => $this->key, 'sens' => $this->dir];
    }

    /** Libellé de la pastille : « Client Z → A », « Montant ↑ »… (flèche sur le tri en cours). */
    public function label(string $key): string
    {
        $option = $this->options[$key];
        if ($key !== $this->key) {
            return $option['label'];
        }

        return $option['labels'][$this->dir] ?? $option['label'].' '.($this->dir === 'asc' ? '↑' : '↓');
    }

    /** Ordre du tri en cours, en clair : « du plus élevé au plus faible ». */
    public function description(): string
    {
        return $this->options[$this->key][$this->dir];
    }
}
