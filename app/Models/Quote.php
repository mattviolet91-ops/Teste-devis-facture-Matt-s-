<?php

namespace App\Models;

use App\Models\Concerns\Searchable;
use App\Models\Concerns\TracksCreator;
use App\Services\ProposalService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Quote extends Model
{
    use Searchable, SoftDeletes, TracksCreator;

    public const STATUSES = [
        'draft' => 'Brouillon',
        'sent' => 'Envoyé',
        'accepted' => 'Accepté',
        'refused' => 'Refusé',
        'expired' => 'Expiré',
        'replaced' => 'Remplacé',
        // Plusieurs propositions pour le même travail : celles que le client n'a pas choisies.
        'not_chosen' => 'Non retenu',
    ];

    protected $fillable = [
        'client_id', 'worksite_id', 'title', 'validity_days', 'discount_type', 'discount_value', 'vat_regime',
        'work_start', 'work_duration', 'waste_estimate', 'show_bank', 'payment_terms', 'notes', 'internal_notes', 'urgent_repair',
        'measurement_id', 'measurement_annex', 'proposal_group', 'proposal_label',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'valid_until' => 'date',
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'refused_at' => 'datetime',
            'viewed_at' => 'datetime',
            'signed_at' => 'datetime',
            'signed_on_site' => 'boolean',
            'urgent_repair' => 'boolean',
            'measurement_annex' => 'boolean',
            'urgent_confirmed_at' => 'datetime',
            'urgent_confirmed_on_site' => 'boolean',
            'follow_up_count' => 'integer',
            'last_follow_up_at' => 'datetime',
            'change_requested_at' => 'datetime',
            'validity_days' => 'integer',
            'show_bank' => 'boolean',
            'discount_value' => 'integer',
            'total_ht' => 'integer',
            'total_vat' => 'integer',
            'total_ttc' => 'integer',
        ];
    }

    /** Ce que ce compte peut voir : tout pour le gérant, seulement les siens pour un commercial. */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $user && ! $user->isAdmin() ? $query->where($query->qualifyColumn('created_by'), $user->id) : $query;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    /** Métré dont le devis a été préparé (surfaces imprimées en annexe si measurement_annex). */
    public function measurement(): BelongsTo
    {
        return $this->belongsTo(Measurement::class);
    }

    /** Chantier (frais, et autres devis ou factures du même chantier). */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class)->withTrashed();
    }

    /** Documents scannés ou ajoutés sur ce document. */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class)->latest('id');
    }

    public function lines(): MorphMany
    {
        return $this->morphMany(DocumentLine::class, 'document')->orderBy('position');
    }

    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id')->withTrashed();
    }

    public function replacedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by_id')->withTrashed();
    }

    /** Factures établies à partir de ce devis (hors avoirs). */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->where('kind', '!=', 'credit')->orderBy('id');
    }

    /** Un devis accepté peut être facturé (acompte, situation, solde…). */
    public function isInvoiceable(): bool
    {
        return $this->status === 'accepted';
    }

    /** Photos imprimées en annexe du PDF. */
    public function interventions(): HasMany
    {
        return $this->hasMany(Intervention::class)->orderBy('starts_on');
    }

    public function photos(): MorphToMany
    {
        return $this->morphToMany(Photo::class, 'document', 'document_photo')->withPivot('position')->orderByPivot('position');
    }

    /** PDF figé au moment de l'envoi. */
    public function snapshot(): MorphOne
    {
        return $this->morphOne(Snapshot::class, 'document')->latestOfMany();
    }

    /** Toutes les versions figées du PDF (la première est celle de l'envoi). */
    public function snapshots(): MorphMany
    {
        return $this->morphMany(Snapshot::class, 'document');
    }

    /** Lien client (créé au premier besoin). */
    public function publicUrl(): string
    {
        if (! $this->public_token) {
            $this->forceFill(['public_token' => Str::random(48)])->saveQuietly();
        }

        return rtrim((string) config('entreprise.client_url'), '/').'/d/'.$this->public_token;
    }

    public function isSigned(): bool
    {
        return $this->signed_at !== null;
    }

    /**
     * Devis signé chez un particulier (signature sur place, dans l'application) : la loi
     * interdit de recevoir un paiement avant 7 jours (art. L221-10 du Code de la
     * consommation). Le jour de la signature ne compte pas : paiement possible à partir
     * du 8e jour. Sans objet pour une signature en ligne (contrat à distance) ou une
     * réparation urgente demandée par le client.
     */
    public function paymentAllowedFrom(): ?Carbon
    {
        return $this->legalSigning()?->signed_at->copy()->startOfDay()->addDays(8);
    }

    /**
     * Signature chez le client qui fait courir ce délai : celle de ce devis ou, pour une
     * nouvelle version, celle d'une version précédente (le délai court toujours depuis la
     * signature chez le client la plus récente). Null : pas de délai.
     */
    public function legalSigning(): ?self
    {
        if ($this->urgent_repair || ! $this->client?->isIndividual()) {
            return null;
        }
        $signing = null;
        $seen = [];
        for ($version = $this; $version && ! in_array($version->id, $seen, true); $version = $version->replaces) {
            $seen[] = $version->id;
            if ($version->signed_at && $version->signed_on_site && ! $version->urgent_repair
                && (! $signing || $version->signed_at->gt($signing->signed_at))) {
                $signing = $version;
            }
        }

        return $signing;
    }

    /**
     * Devis accepté : ce que le client a déjà réglé et ce qu'il lui reste à payer, toutes
     * factures du devis comprises (acompte, situations, solde). Les factures annulées ne
     * comptent pas (leurs règlements passent sur la facture corrigée).
     *
     * @return array{total: int, invoiced: int, paid: int, deposits: Collection<int, Invoice>, deposits_paid: int, other_paid: int, remaining: int, open: Collection<int, Invoice>}
     */
    public function paymentSummary(): array
    {
        // Factures de ce devis et de ses versions précédentes (V1 → V2 : l'acompte suit).
        $ids = [$this->id];
        for ($previous = $this->replaces; $previous && ! in_array($previous->id, $ids, true); $previous = $previous->replaces) {
            $ids[] = $previous->id;
        }
        $invoices = Invoice::query()->whereIn('quote_id', $ids)->where('kind', '!=', 'credit')
            ->whereIn('status', Invoice::ISSUED)->orderBy('id')->get();
        $invoiced = (int) $invoices->sum('total_ttc');
        $paid = (int) $invoices->sum('amount_paid');
        $deposits = $invoices->where('kind', 'deposit')->filter(fn (Invoice $invoice) => $invoice->amount_paid > 0)->values();

        return [
            'total' => (int) $this->total_ttc,
            'invoiced' => $invoiced,
            'paid' => $paid,
            // Acomptes reçus, détaillés ; le reste des règlements (situations, solde…) à part.
            'deposits' => $deposits,
            'deposits_paid' => (int) $deposits->sum('amount_paid'),
            'other_paid' => $paid - (int) $deposits->sum('amount_paid'),
            // Base : le devis, ou plus si des travaux en plus ont été facturés.
            'remaining' => max(0, max((int) $this->total_ttc, $invoiced) - $paid),
            'open' => $invoices->filter(fn (Invoice $invoice) => $invoice->acceptsPayments() && $invoice->balance() > 0)->values(),
        ];
    }

    /**
     * Devis signé chez le client, sans urgence, dans le délai de 7 jours : le client
     * peut encore confirmer qu'il a demandé une intervention urgente.
     */
    public function canConfirmUrgent(): bool
    {
        return ($from = $this->paymentAllowedFrom()) !== null && $from->isFuture() && in_array($this->status, ['accepted'], true);
    }

    /** Le client peut encore accepter en ligne. */
    public function canBeSignedOnline(): bool
    {
        return $this->status === 'sent' && ($this->valid_until === null || ! $this->valid_until->isPast() || $this->valid_until->isToday());
    }

    /** Photos du PDF modifiables : brouillon, ou devis envoyé pas encore accepté. */
    public function photosEditable(): bool
    {
        return $this->isDraft() || ($this instanceof Quote && in_array($this->status, ['sent', 'expired'], true) && ! $this->signed_at);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isFranchise(): bool
    {
        return $this->vat_regime === 'franchise';
    }

    /** Un devis envoyé peut recevoir une réponse du client (acceptation / refus). */
    public function awaitsAnswer(): bool
    {
        return in_array($this->status, ['sent', 'expired'], true);
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Brouillon';
    }

    /**
     * Propositions du même travail (ce devis compris), dans l'ordre A, B, C… : sans les
     * versions remplacées. Vide si le devis n'a pas d'autre proposition.
     *
     * @return Collection<int, Quote>
     */
    public function proposals(): Collection
    {
        return ProposalService::group($this);
    }

    /** Lettre de la proposition (A, B, C…), ou null hors propositions. */
    public function proposalLetter(): ?string
    {
        return $this->proposal_group ? (ProposalService::letters($this->proposals())[$this->id] ?? null) : null;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    /** Devis envoyés sans réponse et encore valables. */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'sent');
    }

    protected function searchableValues(): array
    {
        $number = $this->number;
        $client = $this->client;

        return [
            $number,
            $number ? preg_replace('/^\D+-\d{4}-/', '', $number) : null,
            $this->title,
            $this->proposal_label,
            $client?->displayName(),
            $client?->company_name,
            $client?->last_name,
            $this->worksite?->fullAddress(),
        ];
    }
}
