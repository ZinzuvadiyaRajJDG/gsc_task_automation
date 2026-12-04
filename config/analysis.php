<?php

return [
    // Ordered stages after "queued". Each advance() call performs ONE bounded unit of work (shared-hosting friendly).
    'stages' => ['fetching', 'validating', 'comparing', 'detecting', 'generating'],

    // A run whose heartbeat is older than this is considered abandoned and its lock is released.
    'stale_minutes' => 30,

    // Per-opportunity Gemini generation attempts (initial try + manual/automatic retries).
    'max_generation_attempts' => 3,

    // Whole-run retries of a failed stage.
    'max_run_retries' => 3,

    // Absolute ceiling on tasks per client per cycle, independent of settings.
    'hard_task_cap' => 3,
];
