<?php

namespace App\Services;

use App\Models\InsuranceCertificate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Échéance de l'assurance décennale et attestation en cours. */
class InsuranceService
{
    public const WARNING_DAYS = 15;

    public const DANGER_DAYS = 5;

    /** Au-delà, l'attestation alourdirait chaque devis envoyé : sa version en images, plus légère, est préférée. */
    private const HEAVY = 2 * 1024 * 1024;

    public function __construct(private readonly Settings $settings, private readonly ScanService $scans) {}

    public function validUntil(): ?Carbon
    {
        $date = $this->settings->get('insurance.valid_until');

        return $date ? Carbon::parse($date)->startOfDay() : null;
    }

    /** Jours restants avant l'échéance (négatif : expirée). */
    public function daysLeft(): ?int
    {
        $until = $this->validUntil();

        return $until ? (int) today()->diffInDays($until, false) : null;
    }

    /** « ok », « warning » (15 jours), « danger » (5 jours ou expirée). */
    public function level(): string
    {
        $days = $this->daysLeft();

        return match (true) {
            $days === null => 'ok',
            $days <= self::DANGER_DAYS => 'danger',
            $days <= self::WARNING_DAYS => 'warning',
            default => 'ok',
        };
    }

    public function message(): ?string
    {
        $days = $this->daysLeft();
        if ($days === null || $this->level() === 'ok') {
            return null;
        }

        return match (true) {
            $days < 0 => 'Votre assurance décennale a expiré le '.$this->validUntil()->format('d/m/Y').'. Ajoutez la nouvelle attestation.',
            $days === 0 => 'Votre assurance décennale expire aujourd\'hui. Ajoutez la nouvelle attestation.',
            default => "Votre assurance décennale expire dans $days jour".($days > 1 ? 's' : '').' (le '.$this->validUntil()->format('d/m/Y').'). Pensez à ajouter la nouvelle attestation.',
        };
    }

    /** Attestation en cours : le dernier fichier envoyé (joint aux documents et aux emails). */
    public function currentCertificate(): ?InsuranceCertificate
    {
        return InsuranceCertificate::query()->whereNotNull('path')->latest('id')->first();
    }

    /**
     * Enregistre une période et son attestation. $pages : les pages du PDF en images, lues par le téléphone,
     * car les PDF protégés, trop récents ou trop lourds ne s'ajoutent pas tels quels à la fin des devis.
     *
     * @param  array<string, string>  $insurance
     * @param  list<UploadedFile>  $pages
     */
    public function addCertificate(array $insurance, ?UploadedFile $file, array $pages = [], ?string $name = null): InsuranceCertificate
    {
        $period = collect($insurance)->only(['insurer', 'policy_number', 'valid_from', 'valid_until'])->all();
        // Dates changées d'abord, fichier ajouté ensuite : la même ligne de l'historique est complétée.
        $last = InsuranceCertificate::query()->latest('id')->first();
        $certificate = $last && ! $last->path && $last->valid_until->toDateString() === $period['valid_until'] ? $last : new InsuranceCertificate;
        $certificate->fill($period);
        $certificate->created_by ??= auth()->id();

        if ($file) {
            $certificate->path = $file->store('assurance', 'local');
            $certificate->original_name = Str::limit($file->getClientOriginalName(), 150, '');
        } elseif ($pages) {
            // Fichier trop lourd pour être envoyé : ses pages en images le remplacent.
            $certificate->path = 'assurance/'.Str::random(40).'.pdf';
            $certificate->original_name = Str::limit($name ?: 'attestation.pdf', 150, '');
            Storage::disk('local')->put($certificate->path, $this->scans->toPdf($pages, 'Attestation d\'assurance décennale'));
        }
        $certificate->save();

        if ($file && $pages && (! $this->fits($certificate->path) || Storage::disk('local')->size($certificate->path) > self::HEAVY)) {
            $this->addPages($certificate, $pages);
        }

        return $certificate;
    }

    /**
     * Version de l'attestation ajoutée aux devis et factures quand le fichier de l'assureur ne peut pas l'être (il reste gardé).
     *
     * @param  list<UploadedFile>  $pages
     */
    public function addPages(InsuranceCertificate $certificate, array $pages): void
    {
        Storage::disk('local')->put($certificate->pagesPath(), $this->scans->toPdf($pages, 'Attestation d\'assurance décennale'));
    }

    /** Fichier à ajouter à la fin des devis et factures, s'il y en a un qui peut l'être. */
    public function embeddablePath(InsuranceCertificate $certificate): ?string
    {
        foreach ([$certificate->pagesPath(), $certificate->path] as $path) {
            if ($this->fits($path)) {
                return Storage::disk('local')->path($path);
            }
        }

        return null;
    }

    private function fits(string $path): bool
    {
        return Storage::disk('local')->exists($path) && app(PdfService::class)->canEmbedCertificate(Storage::disk('local')->path($path));
    }
}
