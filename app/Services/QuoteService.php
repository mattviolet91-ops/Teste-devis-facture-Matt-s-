<?php

namespace App\Services;

use App\Models\Client;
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
        // Propositions envoyées ensemble : chacune doit être complète.
        foreach ($this->groupDrafts($quote) as $letter => $other) {
            if ($other->id !== $quote->id && $other->lines()->where('type', 'item')->doesntExist()) {
                $problems[] = "La proposition $letter (".($other->proposal_label ?: 'sans nom').') n\'a aucune prestation : complétez-la ou mettez-la à la corbeille avant l\'envoi.';
            }
        }
        // Nouvelle version d'un devis déjà facturé : elle ne peut pas le remplacer.
        if ($problem = $this->replacementProblem($quote)) {
            $problems[] = $problem;
        }
        // Plusieurs propositions : le client en a déjà accepté une autre.
        $chosen = $quote->proposal_group
            ? $quote->proposals()->first(fn (Quote $q) => $q->status === 'accepted' && (int) $q->id !== (int) $quote->replaces_id)
            : null;
        if ($chosen) {
            $problems[] = "Le client a déjà accepté la proposition {$chosen->number}".($chosen->proposal_label ? " ({$chosen->proposal_label})" : '').' : celle-ci ne peut plus lui être envoyée. Mettez-la à la corbeille, ou dupliquez-la pour en faire un devis séparé.';
        }

        return $problems;
    }

    /**
     * Nouvelle version (brouillon) d'un devis : raison qui l'empêche de remplacer l'ancien
     * (null : possible). Un devis accepté peut être remplacé (le client accepte ensuite la
     * nouvelle version), mais pas un devis facturé : ses acomptes ne seraient pas déduits
     * de la nouvelle version.
     */
    public function replacementProblem(Quote $quote): ?string
    {
        $previous = $quote->isDraft() ? $quote->replaces : null;
        $invoice = $previous?->invoices()->where('status', '!=', 'cancelled')->orderBy('id')->first();
        if (! $invoice) {
            return null;
        }

        return $invoice->isDraft()
            ? "Le devis {$previous->number} a une facture en brouillon : mettez-la d'abord à la corbeille."
            : "Le devis {$previous->number} est déjà facturé ({$invoice->number}) : cette nouvelle version ne peut plus le remplacer. Mettez-la à la corbeille, ou dupliquez-la pour en faire un devis séparé pour les travaux en plus.";
    }

    /**
     * Brouillons d'un groupe de propositions envoyés ensemble (hors modifications en cours
     * d'une proposition déjà envoyée), par lettre. Vide hors propositions.
     *
     * @return array<string, Quote>
     */
    private function groupDrafts(Quote $quote): array
    {
        if (! $quote->proposal_group || $quote->replaces_id) {
            return [];
        }
        $group = $quote->proposals();
        $letters = ProposalService::letters($group);
        $drafts = [];
        foreach ($group as $member) {
            if ($member->isDraft() && ! $member->replaces_id) {
                $drafts[$letters[$member->id]] = $member;
            }
        }

        return count($group) > 1 ? $drafts : [];
    }

    /** Envoi : attribue le numéro, fixe les dates et remplace l'éventuelle version précédente. */
    public function send(Quote $quote): Quote
    {
        // Propositions du même travail : envoyées ensemble, même numéro avec une lettre.
        if ($drafts = $this->groupDrafts($quote)) {
            return DB::transaction(function () use ($quote, $drafts) {
                $numbered = $quote->proposals()->first(fn (Quote $q) => $q->number !== null);
                $base = $numbered ? ProposalService::baseNumber($numbered->number) : $this->numbers->next('quote');
                foreach ($drafts as $letter => $draft) {
                    $number = $base.'-'.$letter;
                    while (Quote::withTrashed()->where('number', $number)->exists()) {
                        $number = $base.'-'.$letter.'-'.Str::upper(Str::random(2));
                    }
                    $draft->number = $number;
                    $this->sendOne($draft);
                }

                return $quote->refresh();
            });
        }

        return DB::transaction(fn () => $this->sendOne($quote));
    }

    private function sendOne(Quote $quote): Quote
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
                // Rendez-vous et frais de l'ancienne version passent sur la nouvelle (fiche chantier à jour).
                app(ProposalService::class)->transfer($quote->replaces, $quote);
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
            // Plusieurs propositions : celles que le client n'a pas choisies sont fermées.
            app(ProposalService::class)->closeOthers($quote);

            return $quote;
        });
    }

    /** Refus ; $wholeGroup : le client refuse toutes les propositions encore ouvertes du même travail. */
    public function refuse(Quote $quote, ?string $reason, bool $wholeGroup = false): Quote
    {
        $targets = collect([$quote]);
        if ($wholeGroup && $quote->proposal_group) {
            $targets = $targets->merge($quote->proposals()->filter(fn (Quote $q) => $q->id !== $quote->id && in_array($q->status, ProposalService::OPEN, true)));
        }
        foreach ($targets as $target) {
            $target->forceFill(['status' => 'refused', 'refused_at' => now(), 'refusal_reason' => $reason ?: null])->save();
            ActivityLogger::log('quote.refused', "Devis {$target->number} refusé", $target, array_filter(['motif' => $reason]));
        }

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
        // Proposition modifiée : la nouvelle version reste dans le groupe, avec sa méthode.
        $copy->proposal_group = $quote->proposal_group;
        $copy->proposal_label = $quote->proposal_label;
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
