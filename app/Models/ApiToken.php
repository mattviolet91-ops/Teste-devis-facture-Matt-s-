<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Clé d'accès à l'API : seule son empreinte SHA-256 est enregistrée, la clé n'est affichée qu'une fois. */
class ApiToken extends Model
{
    /** Portées : ce que la clé permet. */
    public const SCOPES = [
        'claude' => 'Claude (devis brouillons)',
        'argent' => 'App Argent (lecture des paiements et frais)',
        'widget' => 'Widget iPhone (lecture du tableau de bord)',
    ];

    protected $fillable = ['name', 'scope'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Crée une clé et renvoie sa valeur en clair (à copier tout de suite). */
    public static function issue(User $user, string $name, string $scope = 'claude'): string
    {
        $plain = 'mc_'.Str::random(48);
        $token = new self(['name' => $name, 'scope' => $scope]);
        $token->user()->associate($user);
        $token->forceFill(['token_hash' => hash('sha256', $plain)])->save();

        return $plain;
    }

    /** Nom court affiché à côté de la clé. */
    public function badge(): string
    {
        return ['argent' => 'App Argent', 'widget' => 'Widget iPhone'][$this->scope ?: 'claude'] ?? 'Claude';
    }

    /** Ce qui s'arrête quand on révoque la clé. */
    public function revokeNote(): string
    {
        return match ($this->scope ?: 'claude') {
            'argent' => 'L\'app Argent ne recevra plus les paiements et frais.',
            'widget' => 'Le widget iPhone ne sera plus mis à jour.',
            default => 'Claude ne pourra plus créer de devis avec.',
        };
    }

    public static function findByPlain(string $plain): ?self
    {
        return self::query()->where('token_hash', hash('sha256', $plain))->first();
    }
}
