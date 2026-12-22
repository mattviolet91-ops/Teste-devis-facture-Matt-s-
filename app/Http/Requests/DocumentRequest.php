<?php

namespace App\Http\Requests;

use App\Models\VatRate;
use App\Models\Worksite;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Quantity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Champs communs aux devis et aux factures : client, chantier, régime de TVA,
 * remise globale et lignes.
 */
abstract class DocumentRequest extends FormRequest
{
    /** Éditeur : une ligne laissée vide est ignorée (l'API, elle, la signale comme une erreur). */
    protected bool $ignoreBlankLines = true;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    protected function documentRules(): array
    {
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->whereNull('deleted_at')],
            'worksite_id' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:200'],
            'vat_regime' => ['nullable', Rule::in(['franchise', 'assujetti'])],
            'payment_terms' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'discount_type' => ['nullable', Rule::in(['percent', 'amount'])],
            'discount_value' => ['nullable', 'string', 'max:20'],
            'lines' => ['nullable', 'array', 'max:200'],
            'lines.*.type' => ['required', Rule::in(['item', 'section', 'text'])],
            'lines.*.title' => ['nullable', 'string', 'max:255'],
            'lines.*.description' => ['nullable', 'string', 'max:5000'],
            'lines.*.quantity' => ['nullable', 'string', 'max:20'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.unit_price' => ['nullable', 'string', 'max:20'],
            'lines.*.vat_rate' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lines.*.discount_percent' => ['nullable', 'string', 'max:12'],
            'lines.*.discount_mode' => ['nullable', 'in:percent,amount'],
            'lines.*.catalog_item_id' => ['nullable', 'integer', 'exists:catalog_items,id'],
            'lines.*.keep_in_catalog' => ['nullable', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'client_id' => 'client', 'title' => 'objet', 'vat_regime' => 'régime de TVA',
            'lines.*.title' => 'désignation', 'lines.*.quantity' => 'quantité', 'lines.*.unit_price' => 'prix unitaire',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $worksiteId = $this->input('worksite_id');
            if ($worksiteId && ! Worksite::query()->whereKey($worksiteId)->where('client_id', $this->input('client_id'))->exists()) {
                $validator->errors()->add('worksite_id', 'Ce chantier n\'appartient pas au client choisi.');
            }

            if ($this->filled('discount_type') && $this->parsedDiscount() === null) {
                $validator->errors()->add('discount_value', 'Remise invalide.');
            }

            foreach (array_values((array) $this->input('lines', [])) as $index => $line) {
                $number = $index + 1;
                if (! is_array($line) || ($this->ignoreBlankLines && self::isBlank($line))) {
                    continue;
                }
                if (in_array($line['type'] ?? '', ['item', 'section'], true) && trim((string) ($line['title'] ?? '')) === '') {
                    $validator->errors()->add("lines.$index.title", "Ligne $number : la désignation est obligatoire.");
                }
                if (($line['type'] ?? '') !== 'item') {
                    continue;
                }
                if (! Quantity::parse($line['quantity'] ?? null)) {
                    $validator->errors()->add("lines.$index.quantity", "Ligne $number : quantité invalide (ex. 1 ou 12,5).");
                }
                if (self::price($line) === null) {
                    $validator->errors()->add("lines.$index.unit_price", "Ligne $number : prix invalide (ex. 8 ou 8,50).");
                }
                $discount = self::discount($line);
                if (self::discountInEuros($line)) {
                    if ($discount === null || $discount < 0) {
                        $validator->errors()->add("lines.$index.discount_percent", "Ligne $number : remise invalide (ex. 50 ou 49,90 €).");
                    }
                } elseif ($discount === null || $discount < 0 || $discount > 10000) {
                    $validator->errors()->add("lines.$index.discount_percent", "Ligne $number : remise invalide (0 à 100 %).");
                }
            }
        }];
    }

    /**
     * En-tête commun prêt à enregistrer.
     *
     * @param  list<string>  $fields  champs propres au type de document
     * @return array<string, mixed>
     */
    protected function headerAttributes(array $fields): array
    {
        $data = $this->safe()->only(array_merge([
            'client_id', 'worksite_id', 'title', 'vat_regime', 'payment_terms', 'notes', 'internal_notes',
        ], $fields));

        $data['worksite_id'] = ($data['worksite_id'] ?? null) ?: null;
        // Sans choix explicite : régime actuel du document, sinon celui des réglages.
        if (empty($data['vat_regime'])) {
            unset($data['vat_regime']);
        }
        $data['show_bank'] = $this->boolean('show_bank');
        $data['discount_type'] = $this->filled('discount_type') && $this->parsedDiscount() ? $this->input('discount_type') : null;
        $data['discount_value'] = $data['discount_type'] ? $this->parsedDiscount() : 0;

        return $data;
    }

    /**
     * Lignes prêtes à enregistrer (montants en centimes, quantités en millièmes).
     *
     * @return list<array<string, mixed>>
     */
    public function lines(): array
    {
        $defaultRate = (int) (VatRate::query()->where('is_default', true)->value('rate') ?? 0);

        return $this->filledLines()->map(function (array $line) use ($defaultRate) {
            $type = $line['type'];
            $base = [
                'type' => $type,
                'title' => trim((string) ($line['title'] ?? '')) ?: null,
                'description' => trim((string) ($line['description'] ?? '')) ?: null,
                'hide_prices' => $type === 'section' && ! empty($line['hide_prices']),
            ];

            if ($type !== 'item') {
                return $base + ['quantity' => 0, 'unit_price' => 0, 'vat_rate' => 0];
            }

            return $base + [
                'quantity' => Quantity::parse($line['quantity']),
                'unit' => trim((string) ($line['unit'] ?? '')) ?: null,
                'unit_price' => self::price($line) ?? 0,
                'vat_rate' => isset($line['vat_rate']) && $line['vat_rate'] !== '' ? (int) $line['vat_rate'] : $defaultRate,
                'discount_percent' => self::discountInEuros($line) ? 0 : (self::discount($line) ?? 0),
                'discount_amount' => self::discountInEuros($line) ? (self::discount($line) ?? 0) : 0,
                'is_optional' => ! empty($line['is_optional']),
                'is_offered' => ! empty($line['is_offered']),
                'catalog_item_id' => ($line['catalog_item_id'] ?? null) ?: null,
            ];
        })->values()->all();
    }

    /**
     * Pour chaque ligne de lines(), dans le même ordre : cochée « Garder dans ma bibliothèque » ?
     *
     * @return list<bool>
     */
    public function keepInCatalog(): array
    {
        return $this->filledLines()->map(fn (array $line) => ($line['type'] ?? '') === 'item' && ! empty($line['keep_in_catalog']))->values()->all();
    }

    /** Lignes saisies, sans celles laissées vides. */
    private function filledLines(): Collection
    {
        return collect($this->input('lines', []))->reject(fn ($line) => $this->ignoreBlankLines && self::isBlank($line))->values();
    }

    /**
     * Ligne ajoutée puis laissée vide (bouton touché deux fois…) : ignorée à
     * l'enregistrement plutôt que de bloquer tout le devis.
     */
    private static function isBlank(array $line): bool
    {
        $filled = fn (string $key) => trim((string) ($line[$key] ?? '')) !== '';

        return match ($line['type'] ?? '') {
            'section' => ! $filled('title'),
            'text' => ! $filled('description'),
            'item' => ! $filled('title') && ! $filled('description') && ! $filled('unit_price')
                && in_array(trim((string) ($line['quantity'] ?? '')), ['', '1'], true) && ! $filled('discount_percent') && ! $filled('catalog_item_id'),
            default => false,
        };
    }

    /** Champ vide = 0 €. Un montant négatif est permis (déduction d'acompte, reprise…). */
    private static function price(array $line): ?int
    {
        $value = trim((string) ($line['unit_price'] ?? ''));

        return $value === '' ? 0 : Money::parse($value);
    }

    /** Champ vide = pas de remise. Selon le choix de la ligne : % (points de base) ou € (centimes HT). */
    private static function discount(array $line): ?int
    {
        $value = trim((string) ($line['discount_percent'] ?? ''));
        if ($value === '') {
            return 0;
        }

        return self::discountInEuros($line) ? Money::parse($value) : Percent::parse($value);
    }

    /** Remise de la ligne saisie en euros plutôt qu'en %. */
    private static function discountInEuros(array $line): bool
    {
        return ($line['discount_mode'] ?? 'percent') === 'amount';
    }

    private function parsedDiscount(): ?int
    {
        $value = (string) $this->input('discount_value');

        return $this->input('discount_type') === 'percent' ? Percent::parse($value) : Money::parse($value);
    }
}
