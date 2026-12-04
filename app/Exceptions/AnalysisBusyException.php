<?php

namespace App\Exceptions;

use App\Models\AnalysisRun;
use RuntimeException;

/** Raised when an analysis is already active for the client (duplicate click, concurrent request or overlapping cron). */
class AnalysisBusyException extends RuntimeException
{
    public function __construct(public readonly AnalysisRun $run)
    {
        parent::__construct("An analysis (#{$run->id}) is already in progress for this client.");
    }
}
