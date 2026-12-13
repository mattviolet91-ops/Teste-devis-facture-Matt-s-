<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Http\Middleware\RestrictByRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'calendar_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /** Rôles : gérant (tout), commercial (prospects, rendez-vous, devis), compte désactivé. */
    public const ROLES = [
        'admin' => 'Gérant (accès complet)',
        'commercial' => 'Commercial (prospects, rendez-vous, devis)',
    ];

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isCommercial(): bool
    {
        return $this->role === 'commercial';
    }

    /**
     * Le gérant voit tout ; un commercial ne voit que les devis, factures, métrés et rapports
     * qu'il a créés, et que son propre agenda (rendez-vous, chantiers, rappels « pour » lui).
     */
    public function canSee(Quote|Invoice|Intervention|Measurement|Report|null $item): bool
    {
        if (! $item || $this->isAdmin()) {
            return true;
        }

        return $item instanceof Intervention
            ? (int) $item->user_id === (int) $this->id || $item->participants()->whereKey($this->id)->exists()
            : (int) $item->created_by === (int) $this->id;
    }

    /**
     * Modifier un élément du planning : le gérant, ou la personne principale. Un commercial
     * ajouté au rendez-vous d'un autre le voit seulement.
     */
    public function canEdit(Intervention $item): bool
    {
        return $this->isAdmin() || (int) $item->user_id === (int) $this->id;
    }

    /** Le compte peut-il ouvrir cette page ? */
    public function canOpen(string $routeName): bool
    {
        return RestrictByRole::allows($this, $routeName);
    }
}
