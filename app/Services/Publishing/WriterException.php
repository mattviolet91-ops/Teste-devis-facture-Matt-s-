<?php

namespace App\Services\Publishing;

use RuntimeException;

/** La rédaction par l'IA n'a pas abouti ; ce qu'elle a déjà coûté est gardé. */
class WriterException extends RuntimeException
{
    /** @param  array{input_tokens: int, output_tokens: int, cost: float}  $usage */
    public function __construct(string $message, public readonly array $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cost' => 0.0])
    {
        parent::__construct($message);
    }
}
