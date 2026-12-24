<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Chantier publié (ou à publier) dans la rubrique « Réalisations » du site internet.
 * Seule la ville du chantier apparaît : jamais le nom du client ni la rue.
 */
class SitePost extends Model
{
    public const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /** Nombre d'intertitres proposés sur la page de relecture. */
    public const SECTIONS = 4;

    protected $fillable = ['worksite_id', 'work_type', 'city', 'postal_code', 'work_month', 'notes', 'title', 'sections', 'excerpt', 'images'];

    protected function casts(): array
    {
        return [
            'work_month' => 'date',
            'sections' => 'array',
            'images' => 'array',
            'sent_at' => 'datetime',
            'published_at' => 'datetime',
            'ai_cost' => 'decimal:4',
        ];
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isOnline(): bool
    {
        return $this->wp_status === 'publish';
    }

    public function isOnSite(): bool
    {
        return $this->wp_post_id !== null;
    }

    public function statusLabel(): string
    {
        if (! $this->isOnSite()) {
            return 'Pas encore envoyé';
        }

        return match ($this->wp_status) {
            'publish' => 'En ligne sur le site',
            'future' => 'Programmé sur le site',
            'pending' => 'En attente de relecture sur le site',
            'private' => 'Privé sur le site',
            'trash' => 'Dans la corbeille du site',
            default => 'Brouillon sur le site',
        };
    }

    public function statusBadge(): string
    {
        return match (true) {
            $this->isOnline() => 'badge-success',
            $this->isOnSite() => 'badge-info',
            default => '',
        };
    }

    /** « 91 » pour 91300 ; « 2A » / « 2B » en Corse ; « 971 » outre-mer. */
    public static function department(?string $postalCode): ?string
    {
        $code = preg_replace('/\D/', '', (string) $postalCode);
        if (strlen($code) !== 5) {
            return null;
        }
        if (str_starts_with($code, '97') || str_starts_with($code, '98')) {
            return substr($code, 0, 3);
        }
        if (str_starts_with($code, '20')) {
            return (int) substr($code, 0, 3) < 202 ? '2A' : '2B';
        }

        return substr($code, 0, 2);
    }

    public static function monthLabel(?Carbon $month): string
    {
        return $month ? self::MONTHS[$month->month - 1].' '.$month->year : '';
    }

    /** « Démoussage de toiture à Massy (91), décembre 2026 ». */
    public static function makeTitle(string $workType, string $city, ?string $postalCode, ?Carbon $month): string
    {
        $department = self::department($postalCode);
        $title = trim($workType).' à '.trim($city).($department ? ' ('.$department.')' : '');
        $when = self::monthLabel($month);

        return mb_substr($title.($when !== '' ? ', '.$when : ''), 0, 200);
    }

    public function defaultTitle(): string
    {
        return self::makeTitle($this->work_type, $this->city, $this->postal_code, $this->work_month);
    }

    /** Intertitres et paragraphes remplis, dans l'ordre. @return list<array{heading: string, text: string}> */
    public function filledSections(): array
    {
        return array_values(array_filter(
            array_map(fn ($s) => ['heading' => trim((string) ($s['heading'] ?? '')), 'text' => trim((string) ($s['text'] ?? ''))], (array) $this->sections),
            fn ($s) => $s['text'] !== '' || $s['heading'] !== '',
        ));
    }

    public function hasText(): bool
    {
        return collect($this->filledSections())->contains(fn ($s) => $s['text'] !== '');
    }

    /** @return list<array<string, mixed>> */
    public function imageList(): array
    {
        return array_values(array_filter((array) $this->images, fn ($i) => is_array($i) && ! empty($i['path'])));
    }

    /** Adresse du brouillon dans l'administration WordPress. */
    public function editUrl(string $siteUrl): ?string
    {
        return $this->wp_post_id ? rtrim($siteUrl, '/').'/wp-admin/post.php?post='.$this->wp_post_id.'&action=edit' : null;
    }
}
