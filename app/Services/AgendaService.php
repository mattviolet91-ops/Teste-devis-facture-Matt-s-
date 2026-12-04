<?php

namespace App\Services;

use App\Models\Intervention;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Agenda de l'équipe : prévient tout de suite la personne dont l'agenda change
 * (et le gérant quand un commercial change le sien), et repère les chevauchements
 * (deux rendez-vous en même temps, rendez-vous pendant une absence…).
 */
class AgendaService
{
    /** Nom, article et genre de chaque type d'élément (pour accorder les messages). */
    private const NOUNS = [
        'rdv' => ['Rendez-vous', 'un rendez-vous', 'm'],
        'chantier' => ['Chantier', 'un chantier', 'm'],
        'rappel' => ['Rappel', 'un rappel', 'm'],
        'absence' => ['Absence', 'une absence', 'f'],
    ];

    public function __construct(private PushService $push) {}

    /** État d'un élément avant modification, pour comparer après l'enregistrement. */
    public static function snapshot(Intervention $item): array
    {
        return [
            'user_id' => (int) $item->user_id,
            'dates' => $item->starts_on->toDateString().'|'.$item->ends_on->toDateString().'|'.substr((string) $item->start_time, 0, 5).'|'.substr((string) $item->end_time, 0, 5),
            'status' => $item->status,
            'when' => $item->whenLabel(),
            'ends_on' => $item->ends_on->toDateString(),
        ];
    }

    public function created(Intervention $item, User $actor): void
    {
        if (! $this->upcoming($item->ends_on->toDateString()) || $item->status !== 'planned') {
            return;
        }
        $item->loadMissing(['user', 'client', 'worksite']);
        if ($this->reaches($item->user, $actor)) {
            $this->push->send($this->fresh($item).' dans votre agenda', $this->summary($item), route('planning.show', $item), $item->user_id);
        }
        $this->tellManager($item, $actor, 'a ajouté');
    }

    /** @param  array<string, mixed>  $before  self::snapshot() avant la modification */
    public function updated(Intervention $item, array $before, User $actor): void
    {
        if (! $this->upcoming($before['ends_on']) && ! $this->upcoming($item->ends_on->toDateString())) {
            return;
        }
        $item->loadMissing(['user', 'client', 'worksite']);
        $after = self::snapshot($item);
        $reassigned = $before['user_id'] !== $after['user_id'];
        $cancelled = $before['status'] !== 'cancelled' && $after['status'] === 'cancelled';
        $moved = $before['dates'] !== $after['dates'];
        if (! $reassigned && ! $cancelled && ! $moved) {
            return;
        }
        [$noun] = $this->noun($item);
        $url = route('planning.show', $item);

        if ($reassigned) {
            $previous = User::query()->find($before['user_id']);
            if ($this->reaches($previous, $actor)) {
                $this->push->send($noun.' '.$this->agree($item, 'retiré').' de votre agenda', $this->summary($item).' — '.$this->agree($item, 'donné').' à '.($item->user?->name ?? 'une autre personne'), $url, $previous->id);
            }
            if ($item->status === 'planned' && $this->reaches($item->user, $actor)) {
                $this->push->send($this->fresh($item).' dans votre agenda', $this->summary($item), $url, $item->user_id);
            }
        } elseif ($this->reaches($item->user, $actor)) {
            $this->push->send(
                $noun.' '.$this->agree($item, $cancelled ? 'annulé' : 'déplacé'),
                $cancelled ? $this->summary($item) : ucfirst($item->whenLabel()).' (au lieu de '.$before['when'].') — '.$item->heading(),
                $url, $item->user_id,
            );
        }
        $this->tellManager($item, $actor, $cancelled ? 'a annulé' : ($moved ? 'a déplacé' : 'a modifié'));
    }

    public function deleted(Intervention $item, User $actor): void
    {
        if (! $this->upcoming($item->ends_on->toDateString()) || $item->status !== 'planned') {
            return;
        }
        $item->loadMissing(['user', 'client', 'worksite']);
        [$noun] = $this->noun($item);
        $url = route('planning.index', ['date' => $item->starts_on->toDateString()]);
        if ($this->reaches($item->user, $actor)) {
            $this->push->send($noun.' '.$this->agree($item, 'supprimé').' de votre agenda', $this->summary($item), $url, $item->user_id);
        }
        $this->tellManager($item, $actor, 'a supprimé', $url);
    }

    /**
     * Ce qui est déjà prévu pour la même personne au même moment :
     * rendez-vous qui se chevauchent, ou absence ces jours-là.
     *
     * @param  array<string, mixed>  $data  champs validés de l'élément (kind, user_id, starts_on, ends_on, start_time, end_time, status)
     * @return Collection<int, Intervention>
     */
    public function conflicts(array $data, ?int $ignoreId = null): Collection
    {
        $kind = $data['kind'] ?? 'chantier';
        if ($kind === 'rappel' || ($data['status'] ?? 'planned') !== 'planned' || empty($data['user_id'])) {
            return collect();
        }
        // Deux chantiers le même jour, c'est courant (matin / après-midi) : pas d'alerte entre chantiers.
        $wanted = match ($kind) {
            'absence' => ['rdv', 'chantier'],
            'rdv' => ['rdv', 'absence'],
            default => ['absence'],
        };
        $start = substr((string) ($data['start_time'] ?? ''), 0, 5);
        $end = substr((string) ($data['end_time'] ?? ''), 0, 5);

        return Intervention::query()->visible()->where('status', 'planned')->where('user_id', $data['user_id'])
            ->whereIn('kind', $wanted)->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->between(Carbon::parse($data['starts_on']), Carbon::parse($data['ends_on'] ?? $data['starts_on']))
            ->with('client')->orderBy('starts_on')->orderBy('start_time')->get()
            // Deux rendez-vous : seulement si leurs heures se chevauchent.
            ->filter(fn (Intervention $other) => ! ($kind === 'rdv' && $other->kind === 'rdv')
                || (substr((string) $other->start_time, 0, 5) < $end && $start < substr((string) $other->end_time, 0, 5)))
            ->values();
    }

    /** « Léo a déjà : rendez-vous « Visite pour devis » de 9h00 à 10h00 (Mme Dupont) ; absence (Congés) du … » */
    public function describe(Collection $conflicts, ?User $person, bool $self): string
    {
        $list = $conflicts->take(4)->map(function (Intervention $i) {
            [, $article] = $this->noun($i);

            return match ($i->kind) {
                'absence' => 'une absence ('.$i->title.') '.($i->days() > 1 ? 'du '.$i->starts_on->format('d/m').' au '.$i->ends_on->format('d/m') : 'le '.$i->starts_on->format('d/m')),
                'rdv' => $article.' « '.$i->title.' » le '.$i->starts_on->format('d/m').' de '.$i->timeLabel().' à '.$i->timeLabel($i->end_time).($i->client ? ' ('.$i->client->displayName().')' : ''),
                default => $article.' « '.$i->title.' » '.($i->days() > 1 ? 'du '.$i->starts_on->format('d/m').' au '.$i->ends_on->format('d/m') : 'le '.$i->starts_on->format('d/m')).($i->client ? ' ('.$i->client->displayName().')' : ''),
            };
        })->implode(' ; ');
        $more = $conflicts->count() > 4 ? ' (et '.($conflicts->count() - 4).' autre(s))' : '';

        return ($self ? 'Vous avez déjà ' : ($person?->name ?? 'Cette personne').' a déjà ').$list.$more.'. Cochez « Enregistrer quand même » pour confirmer.';
    }

    /** Un commercial change son propre agenda : le gérant est prévenu. */
    private function tellManager(Intervention $item, User $actor, string $verb, ?string $url = null): void
    {
        if ($actor->isAdmin()) {
            return;
        }
        [, $article] = $this->noun($item);
        $this->push->send($actor->name.' '.$verb.' '.$article, $this->summary($item), $url ?? route('planning.show', $item));
    }

    /** La personne est prévenue si ce n'est pas elle qui fait le changement et si son compte est actif. */
    private function reaches(?User $person, User $actor): bool
    {
        return $person !== null && (int) $person->id !== (int) $actor->id && ! $person->disabled_at;
    }

    private function upcoming(string $endsOn): bool
    {
        return $endsOn >= today()->toDateString();
    }

    /** « Nouveau rendez-vous », « Nouvelle absence ». */
    private function fresh(Intervention $item): string
    {
        [$noun, , $gender] = $this->noun($item);

        return ($gender === 'f' ? 'Nouvelle ' : 'Nouveau ').mb_strtolower($noun);
    }

    private function agree(Intervention $item, string $participle): string
    {
        return $participle.($this->noun($item)[2] === 'f' ? 'e' : '');
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function noun(Intervention $item): array
    {
        return self::NOUNS[$item->kind] ?? self::NOUNS['chantier'];
    }

    /** « Mardi 17 novembre de 9h00 à 10h00 — Mme Dupont (Massy) » */
    private function summary(Intervention $item): string
    {
        $city = $item->location ?: ($item->worksite?->city ?? $item->client?->city);

        $what = $item->kind === 'absence' ? 'absence ('.$item->title.')' : $item->title.($item->client ? ' · '.$item->client->displayName() : '');

        return ucfirst($item->whenLabel()).' — '.$what.($city ? ' ('.$city.')' : '');
    }
}
