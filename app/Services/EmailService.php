<?php

namespace App\Services;

use App\Mail\ClientMessage;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\SentEmail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Envoi d'un email au client, avec le PDF du document si demandé, et historique. */
class EmailService
{
    public function __construct(
        private readonly MailSettings $mail,
        private readonly PdfService $pdf,
        private readonly QuoteService $quotes,
        private readonly InvoiceService $invoices,
        private readonly InsuranceService $insurance,
    ) {}

    /**
     * @param  list<string>  $to
     * @param  list<string>  $cc
     */
    public function send(Client $client, Quote|Invoice|null $document, array $to, array $cc, string $subject, string $body, bool $attachPdf, bool $attachInsurance = false, ?string $buttonUrl = null, ?string $buttonLabel = null, ?array $extraPdf = null): SentEmail
    {
        // Un brouillon envoyé par email reçoit son numéro définitif.
        if ($document && $document->isDraft()) {
            $document instanceof Quote ? $this->quotes->send($document) : $this->invoices->send($document);
        }

        if ($document) {
            $replace = ['{numero}' => (string) $document->number, '{lien}' => $document->publicUrl()];
            $subject = strtr($subject, $replace);
            $body = strtr($body, $replace);
        }

        // PDF joint : celui du document, ou un autre PDF (rapport d'intervention) ['content' => …, 'name' => …].
        $attachment = $document && $attachPdf ? $this->pdf->filename($document) : ($extraPdf['name'] ?? null);
        $files = [];
        // Plusieurs propositions pour le même travail : les autres propositions ouvertes sont jointes aussi.
        $others = $document instanceof Quote && in_array($document->status, ProposalService::OPEN, true) ? $document->proposals()->filter(
            fn (Quote $q) => $q->id !== $document->id && $q->number && in_array($q->status, ProposalService::OPEN, true)
        ) : collect();
        if ($document && $attachPdf) {
            foreach ($others as $other) {
                $this->pdf->content($other);
                if ($path = $other->load('snapshot')->snapshot?->path) {
                    $files[] = ['path' => $path, 'name' => $this->pdf->filename($other)];
                }
            }
        }
        if ($attachInsurance && ($certificate = $this->insurance->currentCertificate())) {
            $extension = pathinfo($certificate->path, PATHINFO_EXTENSION) ?: 'pdf';
            $files[] = ['path' => $certificate->path, 'name' => 'Attestation assurance décennale.'.$extension];
        }

        $log = new SentEmail([
            'client_id' => $client->id,
            'to' => implode(', ', $to),
            'cc' => $cc ? implode(', ', $cc) : null,
            'subject' => $subject,
            'body' => $body,
            'attachment' => collect([$attachment, ...array_map(fn ($f) => $f['name'], array_filter($files, fn ($f) => ! str_starts_with($f['name'], 'Attestation'))), collect($files)->contains(fn ($f) => str_starts_with($f['name'], 'Attestation')) ? 'Attestation d\'assurance' : null])->filter()->implode(' + ') ?: null,
            'sent_by' => auth()->id(),
        ]);
        $log->document()->associate($document);

        try {
            $message = Mail::to($to)->cc($cc);
            if ($bcc = $this->mail->bccAddress()) {
                $message->bcc($bcc);
            }
            $message->send(new ClientMessage(
                $subject, $body, $attachment ? ($document && $attachPdf ? $this->pdf->content($document) : $extraPdf['content']) : null, $attachment, $files,
                $buttonUrl ?? $document?->publicUrl(), $buttonLabel ?? ($document ? ($others->isNotEmpty() ? 'Voir les propositions et choisir' : $this->buttonLabel($document)) : null),
            ));
            $log->status = 'sent';
        } catch (Throwable $e) {
            Log::warning('Échec d\'envoi d\'email', ['error' => $e->getMessage()]);
            $log->status = 'failed';
            $log->error = mb_substr($e->getMessage(), 0, 500);
        }

        $log->save();

        ActivityLogger::log(
            $log->isSent() ? 'email.sent' : 'email.failed',
            ($log->isSent() ? 'Email envoyé à ' : 'Échec de l\'email à ').$log->to.' : « '.$subject.' »',
            $document ?? $client,
        );

        return $log;
    }

    private function buttonLabel(Quote|Invoice $document): string
    {
        return match (true) {
            $document instanceof Quote => 'Voir et accepter le devis',
            $document->isCredit() => 'Voir l\'avoir',
            default => 'Voir la facture',
        };
    }
}
