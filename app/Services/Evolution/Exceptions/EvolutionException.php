<?php

namespace App\Services\Evolution\Exceptions;

use RuntimeException;

/**
 * Base for every failure talking to the Evolution gateway. Messages are safe
 * to log but never shown verbatim to tenants (they may contain gateway details).
 */
class EvolutionException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $response
     */
    public function __construct(string $message, public readonly ?int $status = null, public readonly ?array $response = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $status ?? 0, $previous);
    }
}
