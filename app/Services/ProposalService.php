<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Intervention;
use App\Models\PaymentRequest;
use App\Models\Quote;
use App\Support\Money;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Plusieurs propositions pour le même travail, réalisé selon des méthodes différentes
 * (ex. A : tuiles, B : bac acier, C : réparation). Chaque proposition est un devis complet ;
 * elles sont envoyées ensemble, avec le même numéro et une lettre (DEV-2026-0045-A, -B…),
 * et le client en choisit une : les autres deviennent « Non retenu ».
 */
class ProposalService
{
    /** Statuts d'une proposition encore proposée au client. */
    public const OPEN = ['sent', 'expired'];

    /**
     * Propositions du groupe d'un devis (sans les versions remplacées), dans l'ordre des lettres.
     *
     * @return Collection<int, Quote>
     */
    public static function group(Quote $quote): Collection
    {
        if (! $quote->proposal_group) {
            return collect();
        }
        $quotes = Quote::query()->where('proposal_group', $quote->proposal_group)->where('status', '!=', 'replaced')->orderBy('id')->get();
        $letters = self::letters($quotes);

        return $quotes->sortBy(fn (Quote $q) => ($letters[$q->id] ?? 'Z').'-'.str_pad((string) $q->id, 12, '0', STR_PAD_LEFT))->values();
    }

    /** « DEV-2026-0045-B » ou « DEV-2026-0045-B-V2 » → « B » ; sinon null. */
    public static function letterFromNumber(?string $number): ?string
    {
        return $number && preg_match('/-([A-Z])(?:-V\d+)?$/', $number, $m) ? $m[1] : null;
    }

    /** « DEV-2026-0045-B-V2 » → « DEV-2026-0045 ». */
    public static function baseNumber(string $number): string
    {
        $number = preg_replace('/-V\d+$/', '', $number) ?? $number;

        return preg_replace('/-[A-Z]$/', '', $number) ?? $number;
    }

    /**
     * Lettre de chaque proposition : celle de son numéro ; A pour le devis d'origine numéroté
     * sans lettre ; la même lettre pour une modification en cours ; puis les lettres libres.
     *
     * @param  Collection<int, Quote>  $quotes
     * @return array<int, string>
     */
    public static function letters(Collection $quotes): array
    {
        $letters = [];
        $used = [];
        $byId = $quotes->keyBy('id');
        foreach ($quotes->sortBy('id') as $q) {
            if ($q->number) {
                $letters[$q->id] = self::letterFromNumber($q->number) ?? 'A';
                $used[$letters[$q->id]] = true;
            }
        }
        foreach ($quotes->sortBy('id') as $q) {
            if (! $q->number && $q->replaces_id) {
                $replaced = $byId->get($q->replaces_id) ?? Quote::withTrashed()->find($q->replaces_id);
                if ($replaced?->number) {
                    $letters[$q->id] = self::letterFromNumber($replaced->number) ?? 'A';
                }
            }
        }
        foreach ($quotes->sortBy('id') as $q) {
            if (! isset($letters[$q->id])) {
                $letters[$q->id] = self::nextLetter($used);
                $used[$letters[$q->id]] = true;
            }
        }

        return $letters;
    }

    /** @param  array<string, bool>  $used */
    private static function nextLetter(array $used): string
    {
        foreach (range('A', 'Z') as $letter) {
            if (! isset($used[$letter])) {
                return $letter;
            }
        }

        return 'Z';
    }

    /**
     * Une autre proposition peut-elle partir de ce devis ? Brouillon (pas une modification en cours)
     * ou devis encore proposé au client, et aucune proposition du groupe déjà acceptée.
     *
     * @param  Collection<int, Quote>|null  $group
     */
    public static function canAdd(Quote $quote, ?Collection $group = null): bool
    {
        if (! in_array($quote->status, ['draft', ...self::OPEN], true) || ($quote->isDraft() && $quote->replaces_id)) {
            return false;
        }

        return ! ($group ?? self::group($quote))->contains('status', 'accepted');
    }

    /**
     * Nouvelle proposition (autre méthode) à partir d'un devis : copie modifiable, dans le
     * même groupe. Le devis d'origine entre dans le groupe s'il n'y était pas.
     */
    public function add(Quote $quote, string $currentLabel, string $newLabel): Quote
    {
        return DB::transaction(function () use ($quote, $currentLabel, $newLabel) {
            if (! $quote->proposal_group) {
                $quote->forceFill(['proposal_group' => (string) Str::uuid()])->save();
            }
            if ($currentLabel !== '') {
                $quote->forceFill(['proposal_label' => $currentLabel])->save();
            }
            $copy = app(QuoteService::class)->duplicate($quote, $quote->client);
            $copy->forceFill([
                'proposal_group' => $quote->proposal_group,
                'proposal_label' => $newLabel,
                'project_id' => null,
            ])->save();
            ActivityLogger::log('quote.proposal', 'Autre proposition préparée pour le même travail'.($newLabel !== '' ? ' : '.$newLabel : ''), $copy);

            return $copy;
        });
    }

    /**
     * Le client a choisi une proposition : les autres encore proposées deviennent « Non retenu ».
     * S'il en avait accepté une autre avant (il a changé d'avis), son acceptation est annulée :
     * elle devient « Non retenu » et son chantier, ses interventions et ses frais passent sur la nouvelle.
     *
     * @return list<Quote>
     */
    public function closeOthers(Quote $chosen): array
    {
        if (! $chosen->proposal_group) {
            return [];
        }
        $closed = [];
        $others = Quote::query()->where('proposal_group', $chosen->proposal_group)->whereKeyNot($chosen->id)
            ->whereIn('status', [...self::OPEN, 'accepted'])->orderBy('id')->get();
        foreach ($others as $other) {
            if ($other->status === 'accepted') {
                if ($problem = $this->switchProblem($other)) {
                    throw new \RuntimeException($problem);
                }
                $this->transfer($other, $chosen);
                $other->forceFill(['status' => 'not_chosen'])->save();
                ActivityLogger::log('quote.switched', "Acceptation de la proposition {$other->number} annulée : le client a choisi la proposition {$chosen->number} à la place", $other);
            } else {
                $other->forceFill(['status' => 'not_chosen'])->save();
                ActivityLogger::log('quote.not_chosen', "Proposition {$other->number} non retenue : le client a choisi {$chosen->number}", $other);
            }
            $closed[] = $other;
        }

        return $closed;
    }

    /** Proposition déjà acceptée dans le groupe de ce devis (autre que lui), s'il y en a une. */
    public static function chosen(Quote $quote): ?Quote
    {
        return $quote->proposal_group
            ? Quote::query()->where('proposal_group', $quote->proposal_group)->whereKeyNot($quote->id)->where('status', 'accepted')->first()
            : null;
    }

    /**
     * L'acceptation d'une proposition peut-elle être annulée au profit d'une autre ?
     * Non si elle est déjà facturée (même en brouillon) ou si un paiement lui est demandé.
     */
    public function switchProblem(Quote $accepted): ?string
    {
        $invoice = $accepted->invoices()->where('status', '!=', 'cancelled')->orderBy('id')->first();
        if ($invoice) {
            return $invoice->isDraft()
                ? "La proposition {$accepted->number} a une facture en brouillon : mettez-la à la corbeille avant de changer de proposition."
                : "La proposition {$accepted->number} est déjà facturée ({$invoice->number}) : faites d'abord un avoir, puis changez de proposition.";
        }
        if (PaymentRequest::query()->where('quote_id', $accepted->id)->whereIn('status', ['pending', 'paid'])->exists()) {
            return "Un paiement est demandé ou reçu sur la proposition {$accepted->number} : annulez ou remboursez-le avant de changer de proposition.";
        }

        return null;
    }

    /** Raison qui empêche de reproposer au client une proposition « Non retenu » (null : possible). */
    public function reopenProblem(Quote $quote): ?string
    {
        if ($quote->status !== 'not_chosen') {
            return 'Seule une proposition « Non retenu » peut être reproposée au client.';
        }
        if ($quote->isSigned()) {
            return 'Cette proposition a déjà été signée puis remplacée : pour la refaire, dupliquez-la en un nouveau devis.';
        }
        $chosen = self::chosen($quote);
        if (! $chosen) {
            return 'Aucune autre proposition n\'est acceptée : rien à changer.';
        }

        return $this->switchProblem($chosen);
    }

    /**
     * Le client préfère finalement cette proposition : elle redevient « Envoyé » (nouvelle validité).
     * L'autre reste acceptée tant qu'il n'a pas accepté celle-ci (en signant, ou noté par l'entreprise).
     */
    public function reopen(Quote $quote): Quote
    {
        $chosen = self::chosen($quote);
        $quote->forceFill([
            'status' => 'sent',
            'valid_until' => today()->addDays(max(1, (int) $quote->validity_days)),
        ])->save();
        ActivityLogger::log('quote.reopened', "Proposition {$quote->number} reproposée au client : la proposition {$chosen?->number} reste acceptée tant qu'il n'a pas accepté celle-ci", $quote);

        return $quote;
    }

    /** Le client garde finalement la proposition qu'il avait acceptée : celle-ci redevient « Non retenu ». */
    public function keepChosen(Quote $quote, bool $byClient = false): Quote
    {
        $chosen = self::chosen($quote);
        $quote->forceFill(['status' => 'not_chosen'])->save();
        ActivityLogger::log('quote.not_chosen', "Proposition {$quote->number} de nouveau non retenue : ".($byClient ? 'le client' : 'l\'entreprise indique que le client')." garde la proposition {$chosen?->number}", $quote);

        return $quote;
    }

    /** Chantier, interventions prévues et frais de l'ancien devis (proposition ou version) passent sur le nouveau. */
    public function transfer(Quote $from, Quote $to): void
    {
        if ($from->project_id && ! $to->project_id) {
            $to->forceFill(['project_id' => $from->project_id])->save();
        }
        Intervention::query()->where('quote_id', $from->id)->update(['quote_id' => $to->id]);
        Expense::query()->where('quote_id', $from->id)->update(['quote_id' => $to->id]);
    }

    /**
     * Propositions présentées au client quand ce devis part (email ou relance) : lui-même, les autres
     * encore proposées et, s'il part pour la première fois, les autres brouillons du groupe (envoyés avec lui).
     *
     * @return Collection<int, Quote>
     */
    public static function offered(Quote $quote): Collection
    {
        if (! $quote->proposal_group || (! $quote->isDraft() && ! in_array($quote->status, self::OPEN, true))) {
            return collect();
        }
        $sendsDrafts = $quote->isDraft() && ! $quote->replaces_id;

        return self::group($quote)->filter(fn (Quote $q) => match (true) {
            (int) $q->id === (int) $quote->id => true,
            (int) $q->id === (int) $quote->replaces_id => false,
            $q->isDraft() => $sendsDrafts && ! $q->replaces_id,
            default => in_array($q->status, self::OPEN, true),
        })->values();
    }

    /** Phrase pour le client : chaque proposition, sa méthode et son montant TTC. Null s'il n'y en a qu'une. */
    public static function clientNote(Quote $quote, bool $reminder = false): ?string
    {
        $offered = self::offered($quote);
        if ($offered->count() < 2) {
            return null;
        }
        $letters = self::letters(self::group($quote));
        $list = $offered->map(fn (Quote $q) => $letters[$q->id].' : '.($q->proposal_label ?: ($q->title ?: 'proposition')).' ('.Money::format((int) $q->total_ttc).')')->implode(' ; ');

        return ($reminder ? 'Pour rappel, nous vous avons fait ' : 'Nous vous faisons ').$offered->count().' propositions pour ces travaux, réalisés selon des méthodes différentes — '.$list.'. '
            .'Le lien ci-dessous vous permet de les comparer, puis d\'accepter en ligne celle qui vous convient.';
    }

    /** Ajoute la phrase après le paragraphe qui cite le devis (sinon après la formule de politesse). */
    public static function withNote(string $body, string $note, Quote $quote): string
    {
        $pieces = preg_split('/(\R[ \t]*\R)/', $body, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$body];
        $target = count($pieces) > 1 ? 0 : null;
        foreach ($pieces as $i => $piece) {
            if ($i % 2 === 0 && (str_contains($piece, '{numero}') || ($quote->number && str_contains($piece, $quote->number)))) {
                $target = $i;
                break;
            }
        }
        if ($target === null) {
            return rtrim($body)."\n\n".$note;
        }
        array_splice($pieces, $target + 1, 0, ["\n\n", $note]);

        return implode('', $pieces);
    }

    /** Clé d'un « devis » pour les comptes : le groupe de propositions, sinon le devis lui-même. */
    public static function offerKey(Quote $quote): string
    {
        return $quote->proposal_group ?: 'q'.$quote->id;
    }

    /** Même clé en SQL, pour compter un groupe de propositions comme un seul devis. */
    public static function offerKeySql(): string
    {
        return 'COALESCE(proposal_group, CAST(id AS CHAR))';
    }
}
