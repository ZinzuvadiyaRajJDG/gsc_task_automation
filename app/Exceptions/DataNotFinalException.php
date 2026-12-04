<?php

namespace App\Exceptions;

use RuntimeException;

/** Search Console has not finalised every date in the selected periods. Retried later for the SAME periods. */
class DataNotFinalException extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $firstIncompleteDate = null)
    {
        parent::__construct($message);
    }
}
