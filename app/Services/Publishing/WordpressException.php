<?php

namespace App\Services\Publishing;

use RuntimeException;

/** Erreur de WordPress, avec un message en clair pour le gérant. */
class WordpressException extends RuntimeException
{
    /** @var array<string, mixed> Données jointes par WordPress (ex. numéro d'une rubrique existante). */
    public array $details = [];

    public function __construct(string $message, public readonly int $status = 0, public readonly string $wpCode = '')
    {
        parent::__construct($message);
    }
}
