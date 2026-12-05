<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Élément du planning : intervention sur un chantier (un ou plusieurs jours) ou rendez-vous. */
class Intervention extends Model
{
    use TracksCreator;

    public const KINDS = [
        'chantier' => 'Chantier',
        'rdv' => 'Rendez-vous',
        'rappel' => 'Rappel',
        'absence' => 'Absence',
    ];

    /** Motifs d'absence proposés (congés, formation…). */
    public const ABSENCE_REASONS = ['Congés', 'Formation', 'Maladie', 'Rendez-vous personnel', 'Autre'];

    /** Objets de rendez-vous proposés. */
    public const APPOINTMENT_TITLES = [
        'Visite pour devis (métré)',
        'Présentation du devis',
        'Réception des travaux',
        'Rendez-vous fournisseur',
        'Expertise / assurance',
    ];

    public const STATUSES = [
        'planned' => 'Prévue',
        'done' => 'Terminée',
        'cancelled' => 'Annulée',
    ];

    protected $fillable = ['user_id', 'kind', 'client_id', 'worksite_id', 'quote_id', 'project_id', 'invoice_id', 'location', 'title', 'starts_on', 'ends_on', 'start_time', 'end_time', 'status', 'notes', 'remind_days', 'remind_client'];

    /** Rappel avant l'intervention ou le rendez-vous. */
    public const REMINDERS = [
        0 => 'Pas de rappel',
        1 => '1 jour avant',
        2 => '2 jours avant',
    ];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'reminded_at' => 'datetime', 'reminder_sent_at' => 'datetime', 'remind_days' => 'integer', 'remind_client' => 'boolean'];
    }

    /** Ce que ce compte peut voir : tout pour le gérant ; pour un commercial, les siens et ceux où il est présent. */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $user && ! $user->isAdmin() ? $query->involving($user->id) : $query;
    }

    /** Éléments où cette personne est la personne principale ou présente. */
    public function scopeInvolving(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where($q->qualifyColumn('user_id'), $userId)
            ->orWhereHas('participants', fn (Builder $p) => $p->whereKey($userId)));
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function report(): HasOne
    {
        return $this->hasOne(Report::class)->latestOfMany();
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class)->withTrashed();
    }

    /** Chantier : regroupe un ou plusieurs devis et factures. */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class)->withTrashed();
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class)->withTrashed();
    }

    /** Interventions qui touchent la période [du, au]. */
    public function scopeBetween(Builder $query, Carbon $from, Carbon $to): Builder
    {
        return $query->whereDate('starts_on', '<=', $to)->whereDate('ends_on', '>=', $from);
    }

    /** Sans client, ou avec un client qui n'est pas à la corbeille. */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('client_id')->orWhereHas('client'));
    }

    public function isAppointment(): bool
    {
        return $this->kind === 'rdv';
    }

    /** Absence (congés, formation…) : la personne n'est pas disponible ces jours-là. */
    public function isAbsence(): bool
    {
        return $this->kind === 'absence';
    }

    /** Nom affiché dans le planning : le client, sinon l'objet du rendez-vous. */
    public function heading(): string
    {
        return $this->client?->displayName() ?? $this->title;
    }

    /** Personne à qui est ce rendez-vous, ce chantier ou ce rappel (son agenda). */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Autres personnes présentes (choisies par le gérant) : l'élément est aussi dans leur agenda. */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'intervention_user')->orderBy('name');
    }

    /**
     * Toutes les personnes de cet élément : la principale, puis les autres présentes.
     *
     * @return Collection<int, User>
     */
    public function people(): Collection
    {
        return collect([$this->user])->merge($this->participants)->filter()->unique('id')->values();
    }

    /** « Moi + Léo Vendeur » (vu par $viewer). */
    public function peopleLabel(?User $viewer = null): string
    {
        return $this->people()->map(fn (User $u) => $viewer && $u->id === $viewer->id ? 'Moi' : $u->name)->implode(' + ');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', 'cancelled');
    }

    public function address(): ?string
    {
        return $this->location ?: ($this->worksite?->fullAddress() ?? $this->client?->fullAddress());
    }

    public function days(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    /** « lundi 12 octobre à 8h00 », « du 12 au 14 octobre ». */
    public function whenLabel(): string
    {
        $start = $this->starts_on->locale('fr');
        $time = $this->start_time ? ' à '.$this->timeLabel() : '';
        if ($this->isAppointment() && $this->start_time && $this->end_time) {
            $time = ' de '.$this->timeLabel().' à '.$this->timeLabel($this->end_time);
        }
        if ($this->days() === 1) {
            return $start->isoFormat('dddd D MMMM').$time;
        }

        return 'du '.$start->isoFormat('dddd D MMMM').$time.' au '.$this->ends_on->locale('fr')->isoFormat('dddd D MMMM');
    }

    /** « 8h00 » */
    public function timeLabel(?string $time = null): string
    {
        $time ??= $this->start_time;
        if (! $time) {
            return '';
        }
        [$hour, $minute] = explode(':', $time);

        return (int) $hour.'h'.$minute;
    }

    /** « 9h00 – 10h00 » (rendez-vous) ou « 8h00 ». */
    public function timeRange(): string
    {
        return $this->timeLabel().($this->end_time ? ' – '.$this->timeLabel($this->end_time) : '');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }
}
