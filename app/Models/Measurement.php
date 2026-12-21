<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

/** Métré : surfaces, ouvertures, longueurs et matériaux choisis (saisies brutes dans data). */
class Measurement extends Model
{
    protected $fillable = ['client_id', 'worksite_id', 'title', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }

    /** Le commercial ne voit que ses métrés ; le gérant voit tout. */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $user && ! $user->isAdmin() ? $query->where($query->qualifyColumn('created_by'), $user->id) : $query;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class)->withTrashed();
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Photos du toit (cotes dessinées dessus avec l'annotation). */
    public function photos(): MorphToMany
    {
        return $this->morphToMany(Photo::class, 'document', 'document_photo')->withPivot('position')->orderByPivot('position');
    }

    /**
     * Lignes « Surfaces » utiles à la maison 3D : le mur d'où une ouverture est déduite, et les lucarnes
     * d'un métré fait avec le modèle de toiture (largeur, hauteur, pente, nombre).
     *
     * @return list<array<string, mixed>>
     */
    public function surfacesFor3d(): array
    {
        $keys = array_flip(['type', 'label', 'shape', 'a', 'h', 'h2', 'slope', 'slope_unit', 'count']);

        return array_map(fn (array $s) => array_intersect_key($s, $keys), array_values(array_filter((array) ($this->data['surfaces'] ?? []), 'is_array')));
    }

    public function photosEditable(): bool
    {
        return true;
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }
}
