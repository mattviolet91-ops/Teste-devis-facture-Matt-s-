<?php

namespace App\Http\Controllers\Concerns;

use App\Models\CatalogItem;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Measurement;
use App\Models\Quote;
use App\Models\TextTemplate;
use App\Models\Unit;
use App\Models\VatRate;
use App\Services\MeasurementCalculator;
use App\Services\Settings;
use App\Support\MaterialLibrary;

/** Données de l'éditeur de lignes, communes aux devis et aux factures. */
trait ProvidesEditorData
{
    /** @return array<string, mixed> */
    protected function editorData(Quote|Invoice $document, Settings $settings): array
    {
        $defaultRate = (int) (VatRate::query()->where('is_default', true)->value('rate') ?? 0);

        return [
            'clients' => Client::query()->with('worksites:id,client_id,label,address,postal_code,city')->alphabetical()->get(),
            'units' => Unit::query()->where('is_active', true)->ordered()->pluck('label', 'code'),
            'vatRates' => VatRate::query()->where('is_active', true)->ordered()->get(),
            'defaultVatRate' => $defaultRate,
            'franchise' => old('vat_regime', $document->vat_regime ?? $settings->get('vat.regime')) === 'franchise',
            'catalog' => CatalogItem::query()->active()->with('category')->orderBy('category_id')->orderBy('position')->get()
                ->map->toPicker($defaultRate)->values(),
            'steps' => TextTemplate::query()->ofType('step')->get(),
            'noteTemplates' => TextTemplate::query()->ofType('note')->get(),
            'paymentTemplates' => TextTemplate::query()->ofType('payment_terms')->get(),
            'measurements' => $this->savedMeasurements(),
        ];
    }

    /**
     * Métrés récents (ceux que ce compte peut voir) avec leurs totaux, pour remplir
     * la quantité d'une ligne depuis le bouton « m² » de l'éditeur.
     *
     * @return list<array<string, mixed>>
     */
    private function savedMeasurements(): array
    {
        $calculator = app(MeasurementCalculator::class);
        $text = fn (float $v) => str_replace("\u{202F}", '', MeasurementCalculator::format($v));

        return Measurement::query()->visibleTo(auth()->user())->latest('updated_at')->limit(40)->get()
            ->map(function (Measurement $m) use ($calculator, $text) {
                $result = $calculator->calculate($m->data ?? []);
                $totals = [];
                foreach (array_filter($result['by_surface']) as $type => $value) {
                    $totals[] = ['label' => MaterialLibrary::SURFACE_TOTALS[$type], 'value' => $text($value), 'unit' => 'm²'];
                }
                if (count($totals) > 1) {
                    $totals[] = ['label' => 'Toutes les surfaces', 'value' => $text(MeasurementCalculator::round(array_sum($result['by_surface']))), 'unit' => 'm²'];
                }
                foreach (array_filter($result['by_length']) as $type => $value) {
                    $totals[] = ['label' => MaterialLibrary::LENGTH_TYPES[$type], 'value' => $text($value), 'unit' => 'ml'];
                }

                return ['id' => $m->id, 'title' => $m->title, 'client_id' => $m->client_id, 'totals' => $totals];
            })
            ->filter(fn (array $m) => $m['totals'] !== [])->values()->all();
    }
}
