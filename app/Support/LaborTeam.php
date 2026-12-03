<?php

namespace App\Support;

use App\Services\Settings;

/**
 * Main d'œuvre : les personnes qui travaillent sur les chantiers, chacune avec son coût
 * d'une heure (centimes HT, salaire et charges compris), et la durée d'une journée.
 * Réglages → Main d'œuvre.
 */
final class LaborTeam
{
    public function __construct(private Settings $settings) {}

    /** @return list<array{key: string, name: string, rate: int|null}> */
    public function people(): array
    {
        return array_values(array_filter(array_map(fn ($p) => [
            'key' => (string) ($p['key'] ?? ''),
            'name' => (string) ($p['name'] ?? ''),
            'rate' => isset($p['rate']) && (int) $p['rate'] > 0 ? (int) $p['rate'] : null,
        ], (array) $this->settings->get('labor.team', [])), fn ($p) => $p['key'] !== '' && $p['name'] !== ''));
    }

    /** @return array{key: string, name: string, rate: int|null}|null */
    public function find(string $key): ?array
    {
        foreach ($this->people() as $person) {
            if ($person['key'] === $key) {
                return $person;
            }
        }

        return null;
    }

    /** Coût moyen d'une heure de l'équipe (pour estimer le prévu), ou null. */
    public function averageRate(): ?int
    {
        $rates = array_filter(array_column($this->people(), 'rate'));

        return $rates ? (int) round(array_sum($rates) / count($rates)) : null;
    }

    /** Durée d'une journée de travail (heures), pour le bouton « Journée ». */
    public function dayHours(): float
    {
        $hours = (float) $this->settings->get('labor.day_hours', 7);

        return $hours > 0 && $hours <= 24 ? $hours : 7.0;
    }
}
