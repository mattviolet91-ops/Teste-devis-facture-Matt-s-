<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
}
