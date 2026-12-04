<?php

namespace App\Services;

use App\Mail\ClientMessage;
use App\Models\Invoice;
use App\Models\Quote;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Actions du client depuis son lien : consultation, acceptation signée,
 * refus ou demande de modification. Chaque action est tracée et vous est
 * signalée par email.
 */
class ClientLinkService
{
    public function __construct(
        private readonly QuoteService $quotes,
        private readonly PdfService $pdf,
        private readonly MailSettings $mail,
        private readonly Settings $settings,
        private readonly PushService $push,
    ) {}

    /** Première ouverture du lien : date enregistrée et notification. */
    public function markViewed(Quote|Invoice $document): void
    {
        if ($document->viewed_at) {
            return;
        }

        $document->forceFill(['viewed_at' => now()])->saveQuietly();
        $label = $document instanceof Quote ? "Devis {$document->number}" : "{$document->kindLabel()} {$document->number}";
        ActivityLogger::log('link.viewed', "$label consulté par le client", $document);
        $this->notify("$label consulté", "{$document->client?->displayName()} vient d'ouvrir $label.", $document);
    }

    /**
     * Acceptation en ligne : nom, signature (image PNG), date, heure et adresse IP.
     * Le PDF est figé de nouveau avec la signature.
     */
    public function sign(Quote $quote, string $name, string $signatureDataUrl, ?string $ip, ?string $userAgent, bool $onSite = false): Quote
    {
        $png = $this->decodeSignature($signatureDataUrl);

        return DB::transaction(function () use ($quote, $name, $png, $ip, $userAgent, $onSite) {
            $path = 'signatures/'.$quote->number.'-'.Str::random(8).'.png';
            Storage::disk('local')->put($path, $png);

            $quote->forceFill([
                'signed_name' => $name,
                'signature_path' => $path,
                'signed_at' => now(),
                'signed_ip' => $ip,
                'signed_user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null,
                'signed_on_site' => $onSite,
            ])->save();
            // Le client change de proposition : celle qu'il avait acceptée sera remplacée.
            $previous = ProposalService::chosen($quote);
            $this->quotes->accept($quote);
            ActivityLogger::log('link.signed', "Devis {$quote->number} signé ".($onSite ? 'sur place' : 'en ligne')." par $name", $quote, ['ip' => $ip]);

            // Version signée du PDF, avec son empreinte : c'est elle qui est servie désormais.
            $this->pdf->freeze($quote->fresh());

            // Signé devant l'artisan : inutile de le prévenir.
            if ($onSite) {
                return $quote;
            }

            $proposal = $quote->proposal_group && $quote->proposals()->count() > 1
                ? ' Proposition choisie : '.$quote->proposalLetter().($quote->proposal_label ? ' — '.$quote->proposal_label : '').' ; les autres sont marquées « Non retenu ».'
                    .($previous ? " Elle remplace la proposition {$previous->number} qu'il avait acceptée : son chantier et ses interventions passent sur celle-ci." : '')
                : '';
            $this->notify(
                "Devis {$quote->number} accepté",
                "Bonne nouvelle : {$quote->client?->displayName()} a accepté et signé en ligne le devis {$quote->number} "
                ."({$this->money($quote->total_ttc)}) le ".now()->format('d/m/Y à H:i').'.'.$proposal,
                $quote,
            );

            return $quote;
        });
    }

    /**
     * Intervention urgente déclarée après la signature : le client confirme, en signant,
     * l'avoir expressément demandée (art. L221-10 et L221-28 du Code de la consommation).
     * Le paiement devient possible sans attendre 7 jours ; les factures déjà envoyées
     * retrouvent leur échéance normale. Le devis signé n'est pas modifié.
     */
    public function confirmUrgent(Quote $quote, string $name, string $reason, string $signatureDataUrl, ?string $ip, bool $onSite): Quote
    {
        $png = $this->decodeSignature($signatureDataUrl);

        return DB::transaction(function () use ($quote, $name, $reason, $png, $ip, $onSite) {
            $path = 'signatures/'.$quote->number.'-urgence-'.Str::random(8).'.png';
            Storage::disk('local')->put($path, $png);

            $quote->forceFill([
                'urgent_repair' => true,
                'urgent_confirmed_at' => now(),
                'urgent_reason' => $reason,
                'urgent_signed_name' => $name,
                'urgent_signature_path' => $path,
                'urgent_confirmed_ip' => $ip,
                'urgent_confirmed_on_site' => $onSite,
            ])->save();

            foreach ($quote->invoices()->whereIn('status', Invoice::OPEN)->get() as $invoice) {
                if ($invoice->legalPaymentFrom()) {
                    $invoice->forceFill(['due_date' => $invoice->issue_date->copy()->addDays((int) $invoice->due_days)])->save();
                    $this->pdf->regenerate($invoice);
                }
            }

            ActivityLogger::log('quote.urgent', "Intervention urgente confirmée par $name ".($onSite ? 'sur place' : 'en ligne')." : $reason", $quote, ['ip' => $ip]);

            if (! $onSite) {
                $this->notify(
                    "Devis {$quote->number} : urgence confirmée",
                    "{$quote->client?->displayName()} a confirmé en ligne avoir demandé une intervention urgente ($reason). Le paiement est possible sans attendre 7 jours.",
                    $quote,
                );
            }

            return $quote;
        });
    }

    public function refuse(Quote $quote, ?string $comment): Quote
    {
        // Plusieurs propositions : le client les refuse toutes.
        $open = $quote->proposals()->filter(fn (Quote $q) => in_array($q->status, ProposalService::OPEN, true))->pluck('number')->all();
        $this->quotes->refuse($quote, $comment ? 'Refus en ligne : '.$comment : 'Refusé en ligne par le client', true);
        $numbers = count($open) > 1 ? 'les propositions '.implode(', ', $open) : "le devis {$quote->number}";
        $this->notify(
            count($open) > 1 ? 'Propositions '.implode(', ', $open).' refusées' : "Devis {$quote->number} refusé",
            "{$quote->client?->displayName()} a refusé $numbers en ligne.".($comment ? "\n\nSon message :\n$comment" : ''),
            $quote,
        );

        return $quote;
    }

    /** Le client garde la proposition qu'il avait acceptée : celle qui lui était reproposée redevient « Non retenu ». */
    public function keepChosen(Quote $quote, Quote $previous): Quote
    {
        app(ProposalService::class)->keepChosen($quote, byClient: true);
        $this->notify(
            "Le client garde la proposition {$previous->number}",
            "{$quote->client?->displayName()} garde finalement la proposition {$previous->number}"
            .($previous->proposal_label ? " ({$previous->proposal_label})" : '')
            ." : la proposition {$quote->number} est de nouveau « Non retenu ».",
            $previous,
        );

        return $quote;
    }

    public function requestChange(Quote $quote, string $comment): Quote
    {
        $quote->forceFill(['client_comment' => $comment, 'change_requested_at' => now()])->save();
        ActivityLogger::log('link.change_requested', "Demande de modification du client sur le devis {$quote->number}", $quote);
        $this->notify(
            "Demande de modification — devis {$quote->number}",
            "{$quote->client?->displayName()} demande une modification du devis {$quote->number} :\n\n$comment\n\n"
            .'Touchez « Modifier » sur le devis pour lui envoyer la version corrigée.',
            $quote,
        );

        return $quote;
    }

    /** Vérifie et décode l'image de signature envoyée par le navigateur. */
    public function decodeSignature(string $dataUrl): string
    {
        if (! preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
            throw new InvalidArgumentException('Signature invalide.');
        }

        $png = base64_decode($m[1], true);
        if ($png === false || strlen($png) > 600_000 || ! str_starts_with($png, "\x89PNG") || @imagecreatefromstring($png) === false) {
            throw new InvalidArgumentException('Signature invalide.');
        }

        return $png;
    }

    public function notify(string $subject, string $text, Quote|Invoice $document): void
    {
        $this->notifyText($subject, $text, self::adminUrl($document instanceof Quote ? 'quotes.show' : 'invoices.show', $document));
    }

    /**
     * Lien vers l'espace de gestion, même quand l'action vient de l'adresse client
     * (devis.…) : sinon le lien de la notification ouvrirait une page introuvable.
     */
    public static function adminUrl(string $name, mixed $parameters = []): string
    {
        return rtrim((string) config('app.url'), '/').route($name, $parameters, false);
    }

    /** Notification sur le téléphone (si activée), puis email. */
    public function notifyText(string $subject, string $text, string $url): void
    {
        $this->push->send($subject, $text, $url);

        $to = $this->settings->get('company.email');
        if (! $to || ! $this->mail->isConfigured()) {
            return;
        }

        try {
            Mail::to($to)->send(new ClientMessage($subject, "Bonjour,\n\n$text", buttonUrl: $url, buttonLabel: 'Ouvrir dans l\'application'));
        } catch (Throwable $e) {
            Log::warning('Notification non envoyée', ['error' => $e->getMessage()]);
        }
    }

    private function money(int $cents): string
    {
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', Money::format($cents));
    }
}
