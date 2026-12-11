<?php

namespace App\Services;

use App\Http\Controllers\MeasurementController;
use App\Models\Intervention;
use App\Models\Measurement;
use App\Models\Worksite;
use App\Support\MaterialLibrary;
use Illuminate\Support\Facades\Storage;

/**
 * Fiche chantier pour l'équipe : où, quand, avec qui, comment accéder, ce qu'il y a à faire
 * (sans prix), le matériel à charger, l'échafaudage et la dépose, les photos cotées, la météo
 * et les consignes de sécurité. Même contenu pour la page (téléphone) et le PDF.
 */
class SiteSheet
{
    public function __construct(private MeasurementCalculator $calculator, private RoadPermits $permits, private WeatherService $weather) {}

    /** @return array<string, mixed> */
    public function data(Intervention $intervention): array
    {
        $intervention->loadMissing(['client', 'worksite', 'quote.lines', 'participants', 'user']);
        $worksite = $intervention->worksite;
        $client = $intervention->client;
        $quote = $intervention->quote;
        $measurement = $quote?->measurement_id ? Measurement::query()->with('photos')->find($quote->measurement_id) : null;
        $result = $measurement ? $this->calculator->calculate((array) $measurement->data) : null;

        // Contact sur place : celui du chantier, sinon le client.
        $contact = array_values(array_filter([
            $worksite?->contact_name ? trim($worksite->contact_name.' '.($worksite->contact_phone ?? '')) : null,
            $client ? trim($client->displayName().' '.($client->phone ?? '')) : null,
        ]));

        $access = array_values(array_filter([
            $worksite?->accessibility ? 'Accès : '.mb_strtolower(Worksite::ACCESSIBILITY[$worksite->accessibility] ?? $worksite->accessibility) : null,
            $worksite?->levels ? 'Niveaux : '.$worksite->levels : null,
            $worksite?->roof_type ? 'Couverture actuelle : '.mb_strtolower(Worksite::ROOF_TYPES[$worksite->roof_type] ?? $worksite->roof_type) : null,
            $worksite?->roof_pitch ? 'Pente : '.$worksite->roof_pitch : null,
            $worksite?->access_notes,
        ]));

        // Travaux du devis, sans prix ni options ; les fournitures (section « Fournitures ») sont dans le matériel à charger.
        $work = [];
        $section = '';
        foreach ($quote?->lines ?? [] as $line) {
            if ($line->type === 'section') {
                $section = mb_strtolower(trim((string) $line->title));

                continue;
            }
            if ($line->type !== 'item' || $line->is_optional || str_starts_with($section, 'fourniture')) {
                continue;
            }
            $work[] = ['title' => $line->title, 'quantity' => $line->quantity > 0 ? MeasurementCalculator::format($line->quantity / 1000).($line->unit ? ' '.$line->unit : '') : null];
        }

        $measures = [];
        $materials = [];
        if ($result) {
            foreach (array_filter($result['by_surface']) as $type => $total) {
                $measures[] = [MaterialLibrary::SURFACE_TOTALS[$type], MeasurementCalculator::format($total).' m²'];
            }
            foreach (array_filter($result['by_length']) as $type => $total) {
                $measures[] = [MaterialLibrary::LENGTH_TYPES[$type], MeasurementCalculator::format($total).' ml'];
            }
            foreach ($result['materials'] as $m) {
                if (! $m['option'] && $m['quantity'] > 0) {
                    $materials[] = [$m['name'], MeasurementController::orderQuantity($m)];
                }
            }
        }

        $difficulty = $result['time']['extra_labels'] ?? [];
        $weather = $intervention->status === 'planned' ? $this->weather->forIntervention($intervention) : [];
        $permit = $this->permits->reasons($intervention);

        $safety = ['Harnais et ligne de vie, ou garde-corps : obligatoires sur le toit.', 'Baliser le sol sous la zone de travail (chute de tuiles et d\'outils).'];
        if (($result['scaffold']['area'] ?? 0) > 0) {
            $safety[] = 'Échafaudage : vérifier le montage, les garde-corps et les plinthes avant de monter.';
        }
        if (in_array('pente forte', $difficulty, true)) {
            $safety[] = 'Pente forte : échelle de couvreur et crochets de sécurité.';
        }
        if (($result['removal']['kind'] ?? null) === 'fibrociment') {
            $safety[] = 'Fibrociment : amiante possible, ne pas casser ni percer les plaques sans le repérage amiante.';
        }
        if (collect($weather)->contains(fn ($day) => $day['alerts'] !== [])) {
            $safety[] = 'Météo : vent, pluie ou gel annoncés (voir ci-dessous), à vérifier le matin.';
        }

        return [
            'intervention' => $intervention,
            'address' => $intervention->address(),
            'contact' => $contact,
            'access' => $access,
            'work' => $work,
            'measurement' => $measurement,
            'measures' => $measures,
            'materials' => $materials,
            'scaffold' => $result['scaffold'] ?? null,
            'removal' => $result['removal'] ?? null,
            'difficulty' => $difficulty,
            'warnings' => $result['warnings'] ?? [],
            'photos' => $measurement ? $measurement->photos->take(4)->values() : collect(),
            'weather' => $weather,
            'permit' => $permit ? ['reasons' => $permit, 'state' => $this->permits->state($intervention)] : null,
            'safety' => $safety,
        ];
    }

    /** Chemin local d'une photo pour le PDF (version annotée si elle existe), ou null. */
    public static function photoPath(mixed $photo): ?string
    {
        $path = $photo->displayPath();

        return $path && Storage::disk('local')->exists($path) ? Storage::disk('local')->path($path) : null;
    }
}
