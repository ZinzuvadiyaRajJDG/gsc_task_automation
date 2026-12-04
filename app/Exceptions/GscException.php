<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Failure talking to Google Search Console.
 * $kind: auth | permission | quota | transient | invalid | config
 */
class GscException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'transient', public readonly ?int $httpStatus = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function isRetryable(): bool
    {
        return in_array($this->kind, ['quota', 'transient'], true);
    }

    /** Connection-level problems (credentials revoked, no permission). */
    public function isAuthProblem(): bool
    {
        return in_array($this->kind, ['auth', 'permission', 'config'], true);
    }
}
