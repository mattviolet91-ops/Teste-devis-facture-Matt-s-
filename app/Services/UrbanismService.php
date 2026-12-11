<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Secteur protégé autour d'un chantier : abords d'un monument historique, site inscrit ou
 * classé, site patrimonial remarquable (servitudes AC1, AC2, AC4 du Géoportail de l'urbanisme).
 *
 * Services publics de l'IGN, gratuits : la Géoplateforme situe l'adresse du chantier (comme
 * la vue aérienne du métré), puis l'API Carto reçoit seulement le point (longitude, latitude).
 * Fait à la demande (bouton « Vérifier »), jamais pendant l'affichage ; résultat gardé 90 jours.
 */
class UrbanismService
{
    private const GEOCODER = 'https://data.geopf.fr/geocodage/search';

    private const SERVITUDES = 'https://apicarto.ign.fr/api/gpu/assiette-sup-s';

    /** Pour vérifier soi-même, carte du Géoportail de l'urbanisme. */
    public const MAP = 'https://www.geoportail-urbanisme.gouv.fr/map/';

    public const PROTECTIONS = [
        'ac1' => 'Monument historique ou ses abords',
        'ac2' => 'Site inscrit ou classé',
        'ac4' => 'Site patrimonial remarquable',
    ];

    private static function key(string $address): string
    {
        return 'urbanism.sup.'.md5(mb_strtolower(trim($address)));
    }

    /**
     * Dernière vérification pour cette adresse, ou null.
     *
     * @return array{ok: bool, label?: string, zones?: list<array{type: string, label: string, name: string}>, error?: string, checked_at: string}|null
     */
    public function cached(string $address): ?array
    {
        return trim($address) === '' ? null : Cache::get(self::key($address));
    }

    /**
     * Vérifie l'adresse : point de l'adresse, puis servitudes de protection du patrimoine à cet endroit.
     *
     * @return array{ok: bool, label?: string, zones?: list<array{type: string, label: string, name: string}>, error?: string, checked_at: string}
     */
    public function check(string $address): array
    {
        $now = now()->toIso8601String();
        try {
            $feature = Http::timeout(10)->connectTimeout(5)->retry(2, 500, throw: false)->acceptJson()
                ->get(self::GEOCODER, ['q' => $address, 'limit' => 1, 'index' => 'address'])
                ->throw()->json('features.0');
            $point = $feature['geometry']['coordinates'] ?? null;
            if (! $point || (float) ($feature['properties']['score'] ?? 0) < 0.4) {
                // Adresse introuvable : gardé un jour, pour ne pas réessayer en boucle.
                $out = ['ok' => false, 'error' => 'Adresse du chantier introuvable : vérifiez-la, ou consultez la carte du Géoportail de l\'urbanisme.', 'checked_at' => $now];
                Cache::put(self::key($address), $out, now()->addDay());

                return $out;
            }

            $features = Http::timeout(15)->connectTimeout(5)->retry(2, 500, throw: false)->acceptJson()
                ->get(self::SERVITUDES, ['geom' => json_encode(['type' => 'Point', 'coordinates' => [(float) $point[0], (float) $point[1]]])])
                ->throw()->json('features', []);
        } catch (Throwable $e) {
            Log::info('Urbanisme : vérification impossible', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Vérification impossible pour le moment (service de l\'IGN indisponible) : réessayez plus tard, ou consultez la carte du Géoportail de l\'urbanisme.', 'checked_at' => $now];
        }

        $zones = [];
        foreach ((array) $features as $zone) {
            $type = strtolower((string) ($zone['properties']['suptype'] ?? ''));
            if (! isset(self::PROTECTIONS[$type])) {
                continue;
            }
            $name = self::text((string) ($zone['properties']['nomsuplitt'] ?? ''));
            $zones[$type.'|'.$name] = ['type' => $type, 'label' => self::PROTECTIONS[$type], 'name' => $name];
        }

        $out = ['ok' => true, 'label' => (string) ($feature['properties']['label'] ?? $address), 'zones' => array_values($zones), 'checked_at' => $now];
        Cache::put(self::key($address), $out, now()->addDays(90));

        return $out;
    }

    /** Noms parfois mal encodés dans les données publiques (« HÃ´tel » pour « Hôtel ») : réparés. */
    private static function text(string $value): string
    {
        if (str_contains($value, 'Ã') || str_contains($value, 'Â')) {
            $fixed = @iconv('UTF-8', 'Windows-1252', $value);
            if ($fixed !== false && $fixed !== '' && mb_check_encoding($fixed, 'UTF-8')) {
                return $fixed;
            }
        }

        return $value;
    }
}
