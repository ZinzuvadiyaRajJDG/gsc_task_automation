<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * kind: not_ready | limit | auth | model | quota | timeout | server | blocked | incomplete | empty | invalid
 * The message is always safe to store and show (credentials are scrubbed before the exception is built).
 */
class GeminiException extends RuntimeException
{
    /** @param  string[]  $reasons  validation reasons for kind=invalid */
    public function __construct(string $message, public readonly string $kind = 'server', public readonly ?int $status = null, public readonly array $reasons = [], public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    /** Failures where trying again later can help (the pipeline retries these with bounds). */
    public function isTransient(): bool
    {
        return in_array($this->kind, ['quota', 'timeout', 'server', 'incomplete', 'empty'], true);
    }
}
