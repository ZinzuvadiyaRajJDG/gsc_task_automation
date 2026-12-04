<?php

return [
    // How often the host's cron job calls `php artisan schedule:run`. Most cPanel hosts allow 1 minute; some require 5+.
    // Used only to judge heartbeat health (healthy = a real tick within 3x this).
    'cron_interval_minutes' => (int) env('AUTOMATION_CRON_INTERVAL_MINUTES', 5),

    // Wall-clock budget for one tick. Remaining work is picked up by the next tick (shared-hosting friendly).
    'tick_budget_seconds' => (int) env('AUTOMATION_TICK_BUDGET_SECONDS', 40),

    // A cycle still waiting for final GSC data this long after its scheduled slot is marked failed.
    'wait_expiry_hours' => 144,

    // Backoff cap between automatic retries (minutes).
    'max_backoff_minutes' => 1440,

    // Activity log rows older than this are pruned by `seo:prune-logs` (heartbeats are pruned much sooner).
    'log_retention_days' => (int) env('LOG_RETENTION_DAYS', 180),
    'heartbeat_retention_days' => 14,

    'methods' => [
        'friday_thursday' => 'Friday–Thursday weeks (latest completed Fri–Thu vs the Fri–Thu before)',
        'monday_sunday' => 'Monday–Sunday weeks (latest completed Mon–Sun vs the week before)',
        'latest_final' => 'Latest final 7 days vs the 7 days before (rolling)',
    ],
    'days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
];
