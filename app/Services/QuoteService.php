<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Invoice;
use App\Models\Quote;
use App\Services\Concerns\HandlesDocumentLines;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cycle de vie d'un devis : enregistrement du brouillon, envoi (numérotation),
 * réponse du client, nouvelle version, duplication, expiration.
 */
class QuoteService
{
    use HandlesDocumentLines;

    public function __construct(
        private readonly DocumentCalculator $calculator,
        private readonly NumberGenerator $numbers,
        private readonly Settings $settings,
    ) {}

    /**
     * Enregistre l'en-tête (régime de TVA compris) et remplace toutes les lignes du brouillon.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $lines
     */
    public function saveDraft(Quote $quote, array $attributes, array $lines): Quote
    {
        return DB::transaction(function () use ($quote, $attributes, $lines) {
            $quote->fill($attributes);
            $quote->vat_regime ??= $this->settings->get('vat.regime');
            $quote->created_by ??= auth()->id();
            $quote->save();
            $this->replaceLines($quote, $lines);

            return $this->recalculate($quote);
        });
    }

    /** Raisons qui empêchent l'envoi d'un brouillon (liste vide = envoi possible). */
    public function sendingProblems(Quote $quote): array
    {
        $problems = [];
        if ($quote->lines()->where('type', 'item')->doesntExist()) {
            $problems[] = 'Ajoutez au moins une prestation avant d\'envoyer le devis.';
        }
        // Nouvelle version préparée, mais le client a signé l'ancienne entre-temps :
        // l'envoyer effacerait un devis accepté.
        $previous = $quote->replaces;
        if ($previous && ($previous->status === 'accepted' || $previous->invoices()->whereIn('status', Invoice::ISSUED)->exists())) {
            $problems[] = "Le devis {$previous->number} a été accepté entre-temps : cette nouvelle version ne peut plus le remplacer. Mettez-la à la corbeille, ou dupliquez-la pour en faire un devis séparé.";
        }

        return $problems;
    }

    /** Envoi : attribue le numéro, fixe les dates et remplace l'éventuelle version précédente. */
    public function send(Quote $quote): Quote
    {
        return DB::transaction(function () use ($quote) {
            // Devis modifié après envoi : même numéro avec l'indice de version (DEV-2026-0005-V2).
            $quote->number ??= $quote->replaces?->number ? $this->versionNumber($quote->replaces->number) : $this->numbers->next('quote');
            // Lien client secret, créé à l'envoi.
            $quote->public_token ??= Str::random(48);
            $quote->status = 'sent';
            $quote->sent_at = now();
            $quote->issue_date = today();
            $quote->valid_until = today()->addDays($quote->validity_days);
            $quote->save();

            if ($quote->replaces && $quote->replaces->status !== 'replaced') {
                $quote->replaces->forceFill(['status' => 'replaced', 'replaced_by_id' => $quote->id])->save();
                ActivityLogger::log('quote.replaced', "Devis {$quote->replaces->number} remplacé par {$quote->number}", $quote->replaces);
            }

            ActivityLogger::log('quote.sent', "Devis {$quote->number} envoyé", $quote);
            app(PdfService::class)->freeze($quote);

            return $quote;
        });
    }

    public function accept(Quote $quote): Quote
    {
        return DB::transaction(function () use ($quote) {
            $quote->forceFill(['status' => 'accepted', 'accepted_at' => now(), 'refused_at' => null, 'refusal_reason' => null])->save();

            // Le prospect devient client au premier devis accepté.
            if ($quote->client && $quote->client->status !== 'client') {
                $quote->client->forceFill(['status' => 'client'])->save();
            }

            ActivityLogger::log('quote.accepted', "Devis {$quote->number} accepté", $quote);

            return $quote;
        });
    }

    public function refuse(Quote $quote, ?string $reason): Quote
    {
        $quote->forceFill(['status' => 'refused', 'refused_at' => now(), 'refusal_reason' => $reason ?: null])->save();
        ActivityLogger::log('quote.refused', "Devis {$quote->number} refusé", $quote, array_filter(['motif' => $reason]));

        return $quote;
    }

    /**
     * Modification d'un devis déjà envoyé : un brouillon identique qui, une fois
     * envoyé, prend le même numéro avec l'indice de version et remplace l'ancien.
     */
    public function revise(Quote $quote): Quote
    {
        $copy = $this->copy($quote, $quote->client_id, $quote->worksite_id);
        $copy->replaces_id = $quote->id;
        $copy->urgent_repair = $quote->urgent_repair;
        // La nouvelle version reste dans le même chantier.
        $copy->project_id = $quote->project_id;
        $copy->save();

        ActivityLogger::log('quote.revised', "Nouvelle version en préparation pour le devis {$quote->number}", $quote);

        return $copy;
    }

    /** « DEV-2026-0005 » → « DEV-2026-0005-V2 », « …-V2 » → « …-V3 » (jamais un numéro déjà pris). */
    public function versionNumber(string $previous): string
    {
        $base = preg_replace('/-V\d+$/', '', $previous) ?? $previous;
        $version = preg_match('/-V(\d+)$/', $previous, $m) ? (int) $m[1] + 1 : 2;
        while (Quote::withTrashed()->where('number', $base.'-V'.$version)->exists()) {
            $version++;
        }

        return $base.'-V'.$version;
    }

    public function duplicate(Quote $quote, Client $client): Quote
    {
        $worksite = $client->id === $quote->client_id ? $quote->worksite_id : $client->worksites()->value('id');
        $copy = $this->copy($quote, $client->id, $worksite);
        ActivityLogger::log('quote.duplicated', 'Devis dupliqué depuis '.$quote->displayNumber(), $copy);

        return $copy;
    }

    /** Passe en « expiré » les devis envoyés dont la validité est dépassée. */
    public function expireOverdue(): int
    {
        return Quote::query()->where('status', 'sent')->whereDate('valid_until', '<', today())->update(['status' => 'expired']);
    }

    private function copy(Quote $quote, int $clientId, ?int $worksiteId): Quote
    {
        return DB::transaction(function () use ($quote, $clientId, $worksiteId) {
            $copy = new Quote($quote->only([
                'title', 'validity_days', 'discount_type', 'discount_value', 'vat_regime', 'work_start', 'work_duration', 'waste_estimate', 'show_bank',
                'payment_terms', 'notes', 'internal_notes',
            ]));
            $copy->client_id = $clientId;
            $copy->worksite_id = $worksiteId;
            $copy->created_by = auth()->id();
            // Même client : le métré relié (et son annexe dans le PDF) suit la copie.
            if ($quote->measurement_id && $clientId === (int) $quote->client_id) {
                $copy->measurement_id = $quote->measurement_id;
                $copy->measurement_annex = $quote->measurement_annex;
            }
            $copy->save();

            foreach ($quote->lines as $line) {
                $copy->lines()->create($line->only($line->getFillable()));
            }

            return $this->recalculate($copy);
        });
    }
}
