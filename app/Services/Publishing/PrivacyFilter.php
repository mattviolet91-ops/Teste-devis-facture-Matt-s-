<?php

namespace App\Services\Publishing;

use App\Models\Worksite;

/**
 * Notes de l'artisan nettoyées avant d'être envoyées à l'IA : nom du client, adresse,
 * téléphone, email et plaque d'immatriculation retirés. Seule la ville reste.
 */
class PrivacyFilter
{
    /** Types de voie, après un numéro (« 12 bis rue des Lilas »). */
    private const NUMBERED = 'rue|avenue|av\.|bd|boulevard|chemin|all[ée]e|impasse|place|route|square|quai|sentier|r[ée]sidence|lotissement|hameau|villa|cit[ée]|ruelle|promenade|esplanade|parvis|rond-point|faubourg';

    /** Types de voie suivis d'un nom propre (« rue Victor Hugo ») ; sans « place » ni « route » (« mise en place Velux »). */
    private const NAMED = 'rue|avenue|av\.|bd|boulevard|chemin|all[ée]e|impasse|square|quai|sentier|r[ée]sidence|lotissement|hameau|villa|cit[ée]|ruelle|promenade|esplanade|parvis|rond-point|faubourg';

    public static function clean(string $text, ?Worksite $worksite = null): string
    {
        if ($worksite) {
            $text = self::withoutClient($text, $worksite);
        }

        $text = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', '[email retiré]', $text) ?? $text;
        $text = preg_replace('/(?:\+33\s?|(?<!\d)0)[1-9](?:[\s.-]?\d{2}){4}(?!\d)/u', '[téléphone retiré]', $text) ?? $text;
        $text = preg_replace('/\b[A-Z]{2}[- ]?\d{3}[- ]?[A-Z]{2}\b/u', '[plaque retirée]', $text) ?? $text;
        $text = preg_replace('/(?<!\d)\d{1,4}\s*(?:bis|ter)?\s*,?\s*(?i:'.self::NUMBERED.')(?!\p{L})[^,.;:\n]{0,50}/u', '[adresse retirée]', $text) ?? $text;
        $text = preg_replace('/(?<!\\p{L})(?i:'.self::NAMED.")(?!\\p{L})\\s*(?:(?i:de la|de l'|du|des|de|d')\\s*)?\\p{Lu}[\\p{L}'-]*(?:\\s+(?:(?i:de la|de l'|du|des|de|d'|la|le|les)\\s*)?\\p{Lu}[\\p{L}'-]*){0,3}/u", '[adresse retirée]', $text) ?? $text;

        return trim($text);
    }

    private static function withoutClient(string $text, Worksite $worksite): string
    {
        $address = trim((string) $worksite->address);
        if ($address !== '') {
            $text = str_ireplace($address, '[adresse retirée]', $text);
            // Même rue dictée sans le numéro : « rue des Lilas ».
            $street = trim((string) preg_replace('/^\d{1,4}\s*(?:bis|ter)?\s*,?\s*/iu', '', $address));
            if (mb_strlen($street) >= 6) {
                $text = str_ireplace($street, '[adresse retirée]', $text);
            }
        }

        $client = $worksite->client;
        $names = array_filter([$client?->company_name, $client?->last_name, $client?->first_name], fn ($n) => mb_strlen(trim((string) $n)) >= 3);
        foreach ($names as $name) {
            $quoted = preg_quote(trim((string) $name), '/');
            $text = preg_replace('/(?<!\p{L})(?:M\.|Mr\.?|Mme\.?|Mlle\.?|Monsieur|Madame|Mademoiselle)\s+'.$quoted.'(?![\p{L}\d])/iu', 'le client', $text) ?? $text;
            $text = preg_replace('/(?<![\p{L}\d])'.$quoted.'(?![\p{L}\d])/iu', 'le client', $text) ?? $text;
        }

        return $text;
    }
}
