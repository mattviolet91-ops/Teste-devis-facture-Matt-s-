<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Str;

/**
 * Rapports et certificats remis au client, avec photos et PDF :
 * - rapport d'intervention : constat, travaux réalisés, préconisations (ex. pour l'assurance) ;
 * - rapport de vérification : état de chaque point de la toiture, état général, préconisations ;
 * - certificat d'entretien et/ou de travaux, numéroté (CERT-2026-0001) ;
 * - procès-verbal de réception des travaux, signé par le client (avec ou sans réserves).
 */
class Report extends Model
{
    use TracksCreator;

    public const KINDS = [
        'intervention' => 'Rapport d\'intervention',
        'verification' => 'Rapport de vérification',
        'certificate' => 'Certificat d\'entretien / de travaux',
        'reception' => 'Procès-verbal de réception',
    ];

    /** Documents qui engagent l'entreprise : réservés au gérant. */
    public const MANAGER_ONLY = ['certificate', 'reception'];

    /** État d'un point contrôlé (rapport de vérification). */
    public const STATES = [
        'ok' => 'Bon état',
        'watch' => 'À surveiller',
        'repair' => 'À réparer',
        'urgent' => 'Urgent',
        'na' => 'Non vérifiable',
    ];

    public const OVERALL = [
        'good' => 'Bon état général',
        'watch' => 'Quelques points à surveiller',
        'works' => 'Travaux à prévoir',
        'urgent' => 'Travaux urgents à réaliser',
    ];

    /** Prochain entretien conseillé (certificat), en mois. */
    public const NEXT_MAINTENANCE = [
        0 => 'Pas de rappel',
        12 => 'Dans 1 an',
        24 => 'Dans 2 ans',
        36 => 'Dans 3 ans',
        60 => 'Dans 5 ans',
    ];

    protected $fillable = ['client_id', 'worksite_id', 'intervention_id', 'kind', 'title', 'visit_date', 'findings', 'work_done', 'recommendations', 'details'];

    protected function casts(): array
    {
        return ['visit_date' => 'date', 'sent_at' => 'datetime', 'details' => 'array'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class)->withTrashed();
    }

    public function intervention(): BelongsTo
    {
        return $this->belongsTo(Intervention::class);
    }

    /** Photos imprimées dans le rapport (même table que les annexes des devis et factures). */
    public function photos(): MorphToMany
    {
        return $this->morphToMany(Photo::class, 'document', 'document_photo')->withPivot('position')->orderByPivot('position');
    }

    /** Le PDF est refait à chaque ouverture : les photos restent modifiables (sauf procès-verbal signé). */
    public function photosEditable(): bool
    {
        return ! $this->isSigned();
    }

    public function isDraft(): bool
    {
        return false;
    }

    /** Lien à envoyer au client (PDF du rapport, sans connexion ; page de signature du procès-verbal). */
    public function publicUrl(): string
    {
        if (! $this->public_token) {
            $this->forceFill(['public_token' => Str::random(48)])->saveQuietly();
        }

        return rtrim((string) config('entreprise.client_url'), '/').'/r/'.$this->public_token;
    }

    public function address(): ?string
    {
        return $this->worksite?->fullAddress() ?? $this->client?->fullAddress();
    }

    public function kind(): string
    {
        return array_key_exists((string) $this->kind, self::KINDS) ? (string) $this->kind : 'intervention';
    }

    public function isManagerOnly(): bool
    {
        return in_array($this->kind(), self::MANAGER_ONLY, true);
    }

    public function detail(string $key, mixed $default = null): mixed
    {
        return data_get($this->details ?? [], $key, $default);
    }

    /** Titre imprimé : « Rapport de vérification », « Certificat d'entretien et de travaux »… */
    public function documentTitle(): string
    {
        return match ($this->kind()) {
            'verification' => 'Rapport de vérification',
            'certificate' => match (true) {
                $this->detail('maintenance') && $this->detail('works') => 'Certificat d\'entretien et de travaux',
                (bool) $this->detail('works') => 'Certificat de travaux',
                default => 'Certificat d\'entretien',
            },
            'reception' => 'Procès-verbal de réception des travaux',
            default => 'Rapport d\'intervention',
        };
    }

    /** Procès-verbal signé par le client : il ne se modifie plus. */
    public function isSigned(): bool
    {
        return $this->kind() === 'reception' && $this->detail('signature.at') !== null;
    }

    /**
     * Points contrôlés avec un état (rapport de vérification), dans l'ordre de saisie.
     *
     * @return list<array{label: string, state: string, comment: ?string}>
     */
    public function checkedItems(): array
    {
        return collect($this->detail('items', []))
            ->filter(fn ($item) => is_array($item) && isset(self::STATES[$item['state'] ?? '']))
            ->map(fn ($item) => ['label' => (string) $item['label'], 'state' => (string) $item['state'], 'comment' => $item['comment'] ?? null])
            ->values()->all();
    }

    /** État général : celui choisi, sinon déduit du point le plus grave. */
    public function overall(): string
    {
        $chosen = $this->detail('overall');
        if (is_string($chosen) && isset(self::OVERALL[$chosen])) {
            return $chosen;
        }
        $states = array_column($this->checkedItems(), 'state');

        return match (true) {
            in_array('urgent', $states, true) => 'urgent',
            in_array('repair', $states, true) => 'works',
            in_array('watch', $states, true) => 'watch',
            default => 'good',
        };
    }
}
