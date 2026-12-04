<?php

/**
 * Detection rules. These are PROPOSED STARTING VALUES, not universal SEO standards:
 * administrators can edit them globally (Settings -> SEO Rules) and override them per client.
 * The effective rule set is snapshotted onto every analysis run.
 */
return [
    'categories' => [
        'click_decline' => 'Meaningful click decline',
        'low_ctr' => 'High impressions, low CTR',
        'growing_impressions' => 'Growing impressions',
    ],

    // type: int|float|array. min/max are inclusive validation bounds.
    'rules' => [
        'min_previous_clicks' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 1000000, 'label' => 'Minimum previous clicks', 'help' => 'A page/query needs at least this many clicks in the previous period before a decline is evaluated (avoids noise).'],
        'min_clicks_lost' => ['type' => 'int', 'default' => 2, 'min' => 1, 'max' => 1000000, 'label' => 'Minimum clicks lost', 'help' => 'Absolute clicks lost needed to flag a decline.'],
        'decline_pct' => ['type' => 'float', 'default' => 20, 'min' => 1, 'max' => 100, 'label' => 'Decline percentage (%)', 'help' => 'Minimum percentage drop in clicks.'],
        'min_query_impressions' => ['type' => 'int', 'default' => 50, 'min' => 1, 'max' => 100000000, 'label' => 'Minimum query impressions', 'help' => 'Current-period impressions a query needs before CTR is judged.'],
        'max_ctr_pct' => ['type' => 'float', 'default' => 0.5, 'min' => 0.01, 'max' => 100, 'label' => 'Maximum CTR (%)', 'help' => 'Queries with CTR below this are "low CTR". Low CTR alone does not prove poor metadata.'],
        'position_min' => ['type' => 'float', 'default' => 1, 'min' => 1, 'max' => 1000, 'label' => 'Target position - best', 'help' => 'Low-CTR queries are only considered inside this average-position range (stronger rankings are more actionable).'],
        'position_max' => ['type' => 'float', 'default' => 20, 'min' => 1, 'max' => 1000, 'label' => 'Target position - worst', 'help' => 'Upper end of the target position range.'],
        'min_page_impressions' => ['type' => 'int', 'default' => 200, 'min' => 1, 'max' => 100000000, 'label' => 'Minimum page impressions', 'help' => 'Current-period impressions a page needs to be considered for growth.'],
        'impression_growth_pct' => ['type' => 'float', 'default' => 20, 'min' => 1, 'max' => 100000, 'label' => 'Impression growth (%)', 'help' => 'Minimum percentage growth in page impressions.'],
        'task_limit' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 3, 'label' => 'Task limit per client per cycle', 'help' => 'Maximum tasks generated per analysis cycle. Never more than 3.'],
        'enabled_categories' => ['type' => 'array', 'default' => ['click_decline', 'low_ctr', 'growing_impressions'], 'label' => 'Enabled categories', 'help' => 'Only enabled categories are detected.'],
        'critical_urls' => ['type' => 'array', 'default' => [], 'label' => 'Business-critical URLs', 'help' => 'One full URL per line. Importance is only ever taken from this explicit list, never inferred from URL text.'],
    ],

    // Detection safety limits (shared-hosting friendly).
    'max_opportunities_per_type' => 200,
    'max_critical_urls' => 200,

    // Priority thresholds on the 0-100 score (see docs/PRIORITY_SCORING.md).
    'priority' => ['high' => 50, 'medium' => 30],
];
