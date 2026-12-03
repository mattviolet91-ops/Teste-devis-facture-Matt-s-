<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Heures passées par une personne sur un chantier (visible par le gérant seul). */
class WorkHour extends Model
{
    use TracksCreator;

    protected $fillable = ['project_id', 'worked_on', 'person_key', 'person_name', 'hours', 'hourly_cost', 'note'];

    protected function casts(): array
    {
        return ['worked_on' => 'date', 'hours' => 'float', 'hourly_cost' => 'integer'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Coût de ces heures (centimes HT), ou null si la personne n'a pas de coût horaire. */
    public function cost(): ?int
    {
        return $this->hourly_cost !== null ? (int) round($this->hours * $this->hourly_cost) : null;
    }
}
