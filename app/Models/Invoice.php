<?php

namespace App\Models;

use App\Models\Concerns\Searchable;
use App\Models\Concerns\TracksCreator;
use App\Services\MyposGateway;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Facture ou avoir. Un avoir (kind = credit) annule une facture envoyée : il
 * a sa propre suite de numéros et ses montants sont enregistrés en positif.
 */
class Invoice extends Model
{
    use Searchable, SoftDeletes, TracksCreator;

    public const KINDS = [
        'standard' => 'Facture',
        'deposit' => 'Facture d\'acompte',
        'progress' => 'Facture de situation',
        'final' => 'Facture de solde',
        'credit' => 'Avoir',
    ];

    public const STATUSES = [
        'draft' => 'Brouillon',
        'sent' => 'Envoyée',
        'partial' => 'Partiellement payée',
        'paid' => 'Payée',
        'cancelled' => 'Annulée',
    ];

    /** Factures émises et non annulées (elles comptent comme facturées). */
    public const ISSUED = ['sent', 'partial', 'paid'];

    /** Factures émises restant à encaisser (tout ou partie). */
    public const OPEN = ['sent', 'partial'];

    protected $fillable = [
        'client_id', 'worksite_id', 'title', 'work_period', 'show_bank', 'due_days', 'discount_type', 'discount_value', 'vat_regime',
        'payment_terms', 'notes', 'internal_notes',
    ];

    protected function casts(): array
    {
        return [
            'issue_date' => 'date',
            'due_date' => 'date',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'paid_at' => 'date',
            'last_reminder_at' => 'datetime',
            'reminder_count' => 'integer',
            'viewed_at' => 'datetime',
            'due_days' => 'integer',
            'show_bank' => 'boolean',
            'percent' => 'integer',
            'discount_value' => 'integer',
            'total_ht' => 'integer',
            'total_vat' => 'integer',
            'total_ttc' => 'integer',
            'amount_paid' => 'integer',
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

    /** Chantier (frais, et autres devis ou factures du même chantier). */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class)->withTrashed();
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class)->withTrashed();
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

    /** Avoir : la facture qu'il annule. */
    public function cancels(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cancels_id')->withTrashed();
    }

    /** Facture annulée : l'avoir émis. */
    public function creditNote(): HasOne
    {
        return $this->hasOne(self::class, 'cancels_id')->where('kind', 'credit');
    }

    /** Facture corrigée : la facture d'origine qu'elle remplace. */
    public function corrects(): BelongsTo
    {
        return $this->belongsTo(self::class, 'corrects_id')->withTrashed();
    }

    /** Facture d'origine : sa version corrigée. */
    public function correction(): HasOne
    {
        return $this->hasOne(self::class, 'corrects_id')->latest('id');
    }

    /** Photos imprimées en annexe du PDF. */
    public function photos(): MorphToMany
    {
        return $this->morphToMany(Photo::class, 'document', 'document_photo')->withPivot('position')->orderByPivot('position');
    }

    /** Frais de la facture (section « Frais », visible par le gérant seul). */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class)->latest('spent_on')->latest('id');
    }

    /** Ce qu'il reste une fois les frais déduits (montant HT de la facture − frais HT). */
    public function remainingAfterExpenses(): int
    {
        return (int) $this->total_ht - (int) $this->expenses->sum(fn (Expense $e) => $e->amountHt());
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('paid_at')->orderBy('id');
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

        return rtrim((string) config('entreprise.client_url'), '/').'/f/'.$this->public_token;
    }

    /**
     * Photos du PDF modifiables en brouillon, et aussi sur une facture envoyée : ce
     * sont des annexes, montants et mentions ne bougent pas. Le PDF est refait et
     * l'ancien reste archivé. Pas sur un avoir ni sur une facture annulée.
     */
    public function photosEditable(): bool
    {
        return $this->isDraft() || (! $this->isCredit() && in_array($this->status, self::ISSUED, true));
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isCredit(): bool
    {
        return $this->kind === 'credit';
    }

    public function isFranchise(): bool
    {
        return $this->vat_regime === 'franchise';
    }

    /** Une facture envoyée et pas entièrement payée peut être corrigée ou annulée par avoir. */
    public function isCorrectable(): bool
    {
        return ! $this->isCredit() && in_array($this->status, self::OPEN, true);
    }

    /** « Supprimer » (annulation par avoir) : toute facture émise, même payée. */
    public function isCancellable(): bool
    {
        return ! $this->isCredit() && in_array($this->status, self::ISSUED, true);
    }

    /** Un paiement peut être enregistré (facture émise, pas un avoir, pas soldée). */
    public function acceptsPayments(): bool
    {
        return ! $this->isCredit() && in_array($this->status, self::OPEN, true);
    }

    public function isOverdue(): bool
    {
        return ! $this->isCredit() && in_array($this->status, self::OPEN, true) && $this->due_date?->lt(today()) && ! $this->paymentWaitUntil();
    }

    public function balance(): int
    {
        return max(0, $this->total_ttc - $this->amount_paid);
    }

    /**
     * Devis signé chez un particulier il y a moins de 7 jours : la facture peut être
     * envoyée, mais aucun paiement ne peut être reçu avant cette date (voir Quote).
     */
    public function paymentWaitUntil(): ?Carbon
    {
        $from = $this->isCredit() ? null : $this->quote?->paymentAllowedFrom();

        return $from && $from->isFuture() ? $from : null;
    }

    /** Envoyée avec une échéance repoussée par le délai légal de 7 jours : date à partir de laquelle elle est payable. */
    public function legalPaymentFrom(): ?Carbon
    {
        if (! $this->due_date || ! $this->issue_date) {
            return null;
        }

        return $this->due_date->gt($this->issue_date->copy()->addDays((int) $this->due_days)) ? $this->due_date : null;
    }

    /** Adresse du paiement par carte (myPOS) proposée au client sur sa facture en ligne, si le paiement est possible. */
    public function cardPaymentUrl(): ?string
    {
        if ($this->isCredit() || ! $this->acceptsPayments() || $this->balance() <= 0 || $this->paymentWaitUntil()) {
            return null;
        }

        // myPOS branché : paiement du montant exact, enregistré automatiquement.
        $mypos = app(MyposGateway::class);
        if ($this->public_token && $mypos->visibleTo(request())) {
            return route('portal.invoice.pay', array_filter(['token' => $this->public_token, 'essai' => $mypos->isTest() ? 1 : null]));
        }

        return null;
    }

    public function reviewRequest(): HasOne
    {
        return $this->hasOne(ReviewRequest::class);
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? 'Facture';
    }

    public function displayNumber(): string
    {
        return $this->number ?? 'Brouillon';
    }

    /** « Facture d'acompte FAC-2026-0001 », « Avoir AV-2026-0001 »… */
    public function fullTitle(): string
    {
        return $this->kindLabel().' '.($this->number ?? '(brouillon)');
    }

    public function statusLabel(): string
    {
        if ($this->isCredit()) {
            return $this->isDraft() ? 'Brouillon' : 'Émis';
        }

        return $this->isOverdue() ? 'En retard' : (self::STATUSES[$this->status] ?? $this->status);
    }

    public function scopeInvoices(Builder $query): Builder
    {
        return $query->where('kind', '!=', 'credit');
    }

    public function scopeCredits(Builder $query): Builder
    {
        return $query->where('kind', 'credit');
    }

    /** Documents numérotés (envoyés / émis), qui comptent dans le chiffre d'affaires. */
    public function scopeIssued(Builder $query): Builder
    {
        return $query->whereNotNull('number');
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->invoices()->whereIn('status', self::OPEN)->whereDate('due_date', '<', today());
    }

    protected function searchableValues(): array
    {
        $number = $this->number;
        $client = $this->client;

        return [
            $number,
            $number ? preg_replace('/^\D+-\d{4}-/', '', $number) : null,
            $this->title,
            $this->quote?->number,
            $client?->displayName(),
            $client?->company_name,
            $client?->last_name,
            $this->worksite?->fullAddress(),
        ];
    }
}
