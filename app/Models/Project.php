<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Chantier : un ou plusieurs devis et leurs factures, avec les frais et les heures passées. Visible par le gérant seul. */
class Project extends Model
{
    protected $fillable = ['client_id', 'worksite_id', 'title'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class)->withTrashed();
    }

    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class)->withTrashed();
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** Heures passées sur le chantier, par personne. */
    public function workHours(): HasMany
    {
        return $this->hasMany(WorkHour::class);
    }
}
