<?php

return [
    /*
    | Search Console reports dates in Pacific Time. This is deliberately separate from the
    | application/scheduling timezone (Asia/Kolkata by default).
    */
    'reporting_timezone' => env('GSC_REPORTING_TIMEZONE', 'America/Los_Angeles'),

    // Most recent reporting date considered final = today (PT) minus this many days.
    'min_lag_days' => (int) env('GSC_MIN_LAG_DAYS', 2),

    'scopes' => [
        'https://www.googleapis.com/auth/webmasters.readonly',
    ],

    // Search Analytics API limits: max 25,000 rows per request.
    'page_size' => 25000,
    // Safety cap per dataset/period to keep memory and execution time bounded on shared hosting.
    'max_rows_per_dataset' => (int) env('GSC_MAX_ROWS_PER_DATASET', 50000),

    // Default search type. Only "web" is the default; others are selectable.
    'search_types' => ['web', 'image', 'video', 'news', 'discover', 'googleNews'],
    'default_search_type' => 'web',

    // Fixed comparison window length (days).
    'period_days' => 7,

    'http_timeout' => 60,

    // Backoff (ms) between retries of quota/transient errors; length = number of retries.
    'retry_backoff_ms' => [1000, 3000],

    // A run still marked "running" after this many minutes is treated as interrupted and its lock released.
    'stale_run_minutes' => 15,
];
