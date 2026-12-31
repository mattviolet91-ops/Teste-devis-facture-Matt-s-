<?php

namespace App\Services;

use App\Models\Intervention;
use App\Models\Invoice;
use App\Models\Measurement;
use App\Models\Photo;
use App\Models\Quote;
use App\Models\Report;
use App\Models\Snapshot;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * PDF des devis, factures et avoirs (mPDF, aux couleurs de l'entreprise).
 *
 * Un brouillon est généré à la demande avec la mention « BROUILLON ». Un
 * document envoyé est figé : son PDF est enregistré à l'envoi (avec son
 * empreinte SHA-256) et c'est toujours ce fichier qui est renvoyé ensuite.
 */
class PdfService
{
    public function __construct(
        private readonly Settings $settings,
        private readonly DocumentCalculator $calculator,
    ) {}

    /**
     * Contenu PDF du document : le fichier figé le plus récent s'il existe, sinon une génération.
     * $original : le PDF tel qu'il a été envoyé (le premier figé), gardé tel quel.
     */
    public function content(Quote|Invoice $document, bool $original = false): string
    {
        if ($document->isDraft()) {
            return $this->render($document);
        }

        if ($original && ($first = $document->snapshots()->oldest('id')->first()) && Storage::disk('local')->exists($first->path)) {
            return Storage::disk('local')->get($first->path);
        }

        $snapshot = $document->snapshot;
        if (! $snapshot || ! Storage::disk('local')->exists($snapshot->path)) {
            $snapshot = $this->freeze($document);
        }

        return Storage::disk('local')->get($snapshot->path);
    }

    /** Génère et enregistre le PDF d'un document envoyé. */
    public function freeze(Quote|Invoice $document): Snapshot
    {
        $pdf = $this->render($document);
        $folder = $document instanceof Quote ? 'devis' : 'factures';
        $path = "documents/$folder/".$document->number.'-'.Str::random(8).'.pdf';

        Storage::disk('local')->put($path, $pdf);

        $snapshot = $document->snapshot()->create([
            'path' => $path,
            'sha256' => hash('sha256', $pdf),
            'size' => strlen($pdf),
        ]);
        $document->setRelation('snapshot', $snapshot);

        return $snapshot;
    }

    /**
     * Nouvelle version du PDF d'une facture envoyée (règlements reçus compris).
     * Les versions précédentes restent archivées, à commencer par celle de l'envoi.
     */
    public function regenerate(Invoice $invoice): ?Snapshot
    {
        if ($invoice->isDraft()) {
            return null;
        }

        try {
            return $this->freeze($invoice->fresh());
        } catch (\Throwable $e) {
            Log::warning('PDF de facture non régénéré', ['invoice' => $invoice->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Nom du fichier proposé : « Devis DEV-2026-0001 - Dupont.pdf ». */
    public function filename(Quote|Invoice $document): string
    {
        $title = ($document instanceof Quote ? 'Devis' : $document->kindLabel()).' '.($document->number ?? 'brouillon');
        $client = $document->client?->displayName();

        return Str::of($title.($client ? ' - '.$client : ''))->ascii()->replaceMatches('/[^A-Za-z0-9 ._\'-]/', '')->squish().'.pdf';
    }

    public function render(Quote|Invoice $document): string
    {
        $html = view('pdf.document', $this->viewData($document))->render();

        $mpdf = $this->mpdf();
        $mpdf->SetTitle(Str::beforeLast($this->filename($document), '.pdf'));
        $mpdf->SetAuthor((string) $this->settings->get('company.trade_name'));
        if ($document->isDraft()) {
            $mpdf->SetWatermarkText('BROUILLON', 0.08);
            $mpdf->showWatermarkText = true;
        }
        $mpdf->WriteHTML($html);

        // Attestation d'assurance décennale (fichier envoyé dans Réglages → Assurance) en dernière page.
        if ($this->annexes($document, $document instanceof Quote)['insurance'] && ($path = $this->certificatePath())) {
            $this->appendCertificate($mpdf, $path);
        }

        return $mpdf->Output('', 'S');
    }

    /** Fichier de l'attestation en cours, s'il y en a un qui peut être ajouté au document. */
    public function certificatePath(): ?string
    {
        $insurance = app(InsuranceService::class);
        $certificate = $insurance->currentCertificate();

        return $certificate ? $insurance->embeddablePath($certificate) : null;
    }

    /** L'attestation peut-elle être insérée dans les PDF ? (PDF protégé ou abîmé : non.) */
    public function canEmbedCertificate(string $path): bool
    {
        $mpdf = $this->mpdf();
        $mpdf->WriteHTML('<p></p>');

        return $this->appendCertificate($mpdf, $path);
    }

    /** Ajoute l'attestation (PDF : ses pages, image : une page) à la fin du document. */
    private function appendCertificate(Mpdf $mpdf, string $path): bool
    {
        // Zone imprimable : entre les marges, au-dessus du pied de page.
        [$left, $top, $width, $height] = [14, 14, 182, 261];

        try {
            if (mime_content_type($path) === 'application/pdf') {
                $pages = $mpdf->setSourceFile($path);
                for ($i = 1; $i <= min($pages, 4); $i++) {
                    $template = $mpdf->importPage($i);
                    $size = $mpdf->getTemplateSize($template);
                    $scale = min($width / $size['width'], $height / $size['height']);
                    $w = $size['width'] * $scale;
                    $h = $size['height'] * $scale;
                    $mpdf->AddPage();
                    $mpdf->useTemplate($template, $left + ($width - $w) / 2, $top, $w, $h);
                }

                return true;
            }

            [$pixelWidth, $pixelHeight] = getimagesize($path) ?: [0, 0];
            if (! $pixelWidth || ! $pixelHeight) {
                return false;
            }
            $mpdf->AddPage();
            $mpdf->WriteHTML('<div style="font-family: montserrat; font-weight: bold; font-size: 14pt; margin-bottom: 8pt;">Attestation d\'assurance décennale</div>');
            $scale = min($width / $pixelWidth, ($height - 14) / $pixelHeight);
            $mpdf->Image($path, $left + ($width - $pixelWidth * $scale) / 2, $top + 12, $pixelWidth * $scale, $pixelHeight * $scale, '', '', false, false);

            return true;
        } catch (\Throwable $e) {
            Log::warning('Attestation d\'assurance non insérée dans le PDF', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /** PDF d'un rapport d'intervention (généré à chaque ouverture). */
    public function renderReport(Report $report): string
    {
        $report->loadMissing(['client', 'worksite', 'photos']);
        $stamp = $this->settings->get('branding.stamp_path');
        $html = view('pdf.report', [
            'report' => $report,
            'company' => $this->settings->group('company'),
            'insurance' => $this->settings->group('insurance'),
            'colors' => $this->settings->group('branding'),
            'logo' => $this->logoPath(),
            // Cachet de l'entreprise, imprimé sur les certificats.
            'stamp' => $stamp && Storage::disk('local')->exists($stamp) ? Storage::disk('local')->path($stamp) : null,
            'refQuote' => ($id = $report->detail('quote_id')) ? Quote::query()->find($id) : null,
            'refInvoice' => ($id = $report->detail('invoice_id')) ? Invoice::query()->find($id) : null,
        ])->render();

        $mpdf = $this->mpdf();
        $mpdf->SetTitle(Str::beforeLast($this->reportFilename($report), '.pdf'));
        $mpdf->SetAuthor((string) $this->settings->get('company.trade_name'));
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** « Rapport d'intervention 2026-10-08 - Dupont.pdf », « Certificat d'entretien CERT-2026-0001 - Dupont.pdf » */
    public function reportFilename(Report $report): string
    {
        $client = $report->client?->displayName();

        return Str::of($report->documentTitle().' '.($report->number ?: $report->visit_date->format('Y-m-d')).($client ? ' - '.$client : ''))
            ->ascii()->replaceMatches('/[^A-Za-z0-9 ._\'-]/', '')->squish().'.pdf';
    }

    /**
     * Liste de matériaux d'un métré, à envoyer au fournisseur (sans prix).
     *
     * @param  list<array<string, mixed>>  $materials
     */
    public function renderMaterialsList(Measurement $measurement, array $materials): string
    {
        $html = view('pdf.materials', [
            'measurement' => $measurement,
            'materials' => $materials,
            'company' => $this->settings->group('company'),
            'colors' => $this->settings->group('branding'),
            'logo' => $this->logoPath(),
        ])->render();

        $mpdf = $this->mpdf();
        $mpdf->SetTitle(Str::beforeLast($this->materialsFilename($measurement), '.pdf'));
        $mpdf->SetAuthor((string) $this->settings->get('company.trade_name'));
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /**
     * Fiche chantier pour l'équipe (sans prix).
     *
     * @param  array<string, mixed>  $data  App\Services\SiteSheet::data()
     */
    public function renderSiteSheet(array $data): string
    {
        $html = view('pdf.site-sheet', $data + [
            'company' => $this->settings->group('company'),
            'colors' => $this->settings->group('branding'),
            'logo' => $this->logoPath(),
        ])->render();

        $mpdf = $this->mpdf();
        $mpdf->SetTitle(Str::beforeLast($this->siteSheetFilename($data['intervention']), '.pdf'));
        $mpdf->SetAuthor((string) $this->settings->get('company.trade_name'));
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', 'S');
    }

    /** « Fiche chantier 2027-01-12 - Réfection Massy.pdf » */
    public function siteSheetFilename(Intervention $intervention): string
    {
        return Str::of('Fiche chantier '.$intervention->starts_on->format('Y-m-d').' - '.$intervention->title)
            ->ascii()->replaceMatches('/[^A-Za-z0-9 ._\'-]/', '')->squish()->limit(120, '').'.pdf';
    }

    /** « Matériaux - Maison Dupont.pdf » */
    public function materialsFilename(Measurement $measurement): string
    {
        return Str::of('Matériaux - '.$measurement->title)->ascii()->replaceMatches('/[^A-Za-z0-9 ._\'-]/', '')->squish()->limit(120, '').'.pdf';
    }

    /** @return array<string, mixed> */
    private function viewData(Quote|Invoice $document): array
    {
        $document->loadMissing(['client', 'worksite', 'lines', 'photos']);
        $isQuote = $document instanceof Quote;
        if (! $isQuote) {
            $document->loadMissing(['quote', 'cancels', 'corrects', 'payments' => fn ($q) => $q->orderBy('paid_at')->orderBy('id')]);
        }

        return [
            'document' => $document,
            'isQuote' => $isQuote,
            'totals' => $this->calculator->calculate(
                $document->lines->map->toCalculation()->values()->all(),
                $document->discount_type,
                (int) $document->discount_value,
                $document->isFranchise(),
            ),
            'company' => $this->settings->group('company'),
            'bank' => $this->settings->group('bank'),
            'insurance' => $this->settings->group('insurance'),
            'pdf' => $this->settings->group('pdf'),
            'vat' => $this->settings->group('vat'),
            'colors' => $this->settings->group('branding'),
            'logo' => $this->logoPath(),
            'annexes' => $this->annexes($document, $isQuote),
            'measurementAnnex' => $isQuote ? $this->measurementAnnex($document) : null,
            'proposal' => $isQuote ? $this->proposal($document) : null,
        ];
    }

    /**
     * Devis faisant partie de plusieurs propositions pour le même travail : lettre, nombre et méthode.
     *
     * @return array{letter: string, count: int, label: ?string}|null
     */
    private function proposal(Quote $quote): ?array
    {
        $group = $quote->proposals();
        if ($group->count() < 2) {
            return null;
        }

        return ['letter' => ProposalService::letters($group)[$quote->id] ?? 'A', 'count' => $group->count(), 'label' => $quote->proposal_label];
    }

    /**
     * Devis : surfaces et longueurs du métré relié, imprimées en annexe (sans prix), si demandé.
     *
     * @return array{title: string, result: array<string, mixed>, aerial: Collection<int, Photo>}|null
     */
    private function measurementAnnex(Quote $quote): ?array
    {
        if (! $quote->measurement_annex || ! $quote->measurement_id) {
            return null;
        }
        $measurement = Measurement::query()->find($quote->measurement_id);
        // Client du devis changé depuis : le métré d'un autre client n'est jamais imprimé.
        if (! $measurement || (int) $measurement->client_id !== (int) $quote->client_id) {
            return null;
        }
        $result = app(MeasurementCalculator::class)->calculate((array) $measurement->data);
        if (collect($result['surfaces'])->sum('area') <= 0 && ! array_filter($result['by_length'])) {
            return null;
        }
        // Images des tracés de la vue aérienne (photos du même client, encore présentes).
        $aerial = Photo::query()->whereIn('id', array_map('intval', (array) ($measurement->data['aerial_photos'] ?? [])))
            ->where('client_id', $quote->client_id)->orderBy('id')->get()
            ->filter(fn (Photo $photo) => Storage::disk('local')->exists($photo->displayPath()))->values();

        return ['title' => $measurement->title, 'result' => $result, 'aerial' => $aerial];
    }

    /** @return array{cover: bool, cgv: bool, insurance: bool} */
    private function annexes(Quote|Invoice $document, bool $isQuote): array
    {
        $pdf = $this->settings->group('pdf');

        return [
            'cover' => ! empty($pdf[$isQuote ? 'cover_quotes' : 'cover_invoices']),
            'cgv' => $isQuote && ! empty($pdf['cgv_enabled']) && trim((string) $pdf['cgv']) !== '',
            'insurance' => ! empty($pdf[$isQuote ? 'insurance_quotes' : 'insurance_invoices']) && $this->certificatePath() !== null,
        ];
    }

    private function logoPath(): ?string
    {
        $uploaded = $this->settings->get('branding.logo_path');
        if ($uploaded && Storage::disk('local')->exists($uploaded)) {
            return Storage::disk('local')->path($uploaded);
        }

        $default = public_path(config('entreprise.default_images.logo'));

        return is_file($default) ? $default : null;
    }

    private function mpdf(): Mpdf
    {
        $tempDir = storage_path('framework/cache/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $fontDirs = (new ConfigVariables)->getDefaults()['fontDir'];
        $fontData = (new FontVariables)->getDefaults()['fontdata'];

        return new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 14,
            'margin_right' => 14,
            'margin_top' => 14,
            'margin_bottom' => 22,
            'margin_footer' => 8,
            'tempDir' => $tempDir,
            'fontDir' => array_merge($fontDirs, [resource_path('fonts')]),
            'fontdata' => $fontData + [
                'figtree' => [
                    'R' => 'Figtree_400Regular.ttf',
                    'I' => 'Figtree_400Regular_Italic.ttf',
                    'B' => 'Figtree_600SemiBold.ttf',
                ],
                'montserrat' => [
                    'R' => 'Montserrat_600SemiBold.ttf',
                    'B' => 'Montserrat_700Bold.ttf',
                ],
            ],
            'default_font' => 'figtree',
            'useSubstitutions' => true,
            'backupSubsFont' => ['dejavusans'],
        ]);
    }
}
