<?php

/**
 * Detection rules. These are PROPOSED STARTING VALUES, not universal SEO standards:
 * administrators can edit them globally (Settings -> SEO Rules) and override them per client.
 * The effective rule set is snapshotted onto every analysis run.
 */
return [
    'categories' => [
        'ranking_opportunity' => 'Keyword close to page 1',
        'page_decline' => 'Page losing visibility',
        'indexing_issue' => 'Page not indexed or blocked',
        'markup_issue' => 'Structured data errors',
        'click_decline' => 'Meaningful click decline',
        'low_ctr' => 'High impressions, low CTR',
        'growing_impressions' => 'Growing impressions',
    ],

    // type: int|float|array. min/max are inclusive validation bounds.
    'rules' => [
        'enabled_categories' => ['type' => 'array', 'default' => ['indexing_issue', 'markup_issue', 'ranking_opportunity', 'page_decline'], 'label' => 'Enabled categories', 'help' => 'Only enabled categories are detected. Indexing, structured-data, keyword-ranking and page-decline checks are on by default; the CTR, click-decline and growth categories are optional.'],
        'inspect_max_pages' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 100, 'label' => 'Indexing check - pages per analysis', 'help' => 'How many of the most visible pages Google is asked about (URL Inspection) each analysis, to find indexing and structured-data problems before Google emails about them. Results are reused for 24 hours. Google allows about 2,000 checks per day per site.'],
        'rank_position_min' => ['type' => 'float', 'default' => 11, 'min' => 1, 'max' => 100, 'label' => 'Keyword ranking - best position', 'help' => 'Keywords whose current average position is in this range are ranking opportunities (11 = top of page 2).'],
        'rank_position_max' => ['type' => 'float', 'default' => 30, 'min' => 1, 'max' => 100, 'label' => 'Keyword ranking - worst position', 'help' => 'Upper end of the ranking-opportunity range. Keywords ranked worse than this are ignored.'],
        'rank_min_impressions' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 100000000, 'label' => 'Keyword ranking - minimum impressions', 'help' => 'Current-period impressions a keyword needs, so only keywords with real search demand become tasks.'],
        'page_decline_min_prev_impressions' => ['type' => 'int', 'default' => 100, 'min' => 1, 'max' => 100000000, 'label' => 'Page decline - minimum previous impressions', 'help' => 'A page must have had at least this many impressions in the previous period (it was regularly visible). Only two periods are compared, so this is not a long-term trend.'],
        'page_decline_pct' => ['type' => 'float', 'default' => 20, 'min' => 1, 'max' => 100, 'label' => 'Page decline - impression drop (%)', 'help' => 'Minimum percentage drop in page impressions. Clicks must also be lower than before.'],
        'page_decline_min_position_drop' => ['type' => 'float', 'default' => 1, 'min' => 0.1, 'max' => 100, 'label' => 'Page decline - minimum position drop', 'help' => 'How many places the average position must have worsened (e.g. 6.0 to 7.0 is a drop of 1).'],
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
        'critical_urls' => ['type' => 'array', 'default' => [], 'label' => 'Business-critical URLs', 'help' => 'One full URL per line. Importance is only ever taken from this explicit list, never inferred from URL text.'],
    ],

    // Google URL Inspection (indexing / structured-data checks).
    'inspection' => [
        'reuse_hours' => 24,           // a page inspected more recently than this is not asked about again
        'max_age_hours' => 72,         // older results are never used to create findings
        'time_budget_seconds' => 45,   // stop asking Google after this long in one analysis step (shared hosting)
    ],

    // Detection safety limits (shared-hosting friendly).
    'max_opportunities_per_type' => 200,
    'max_critical_urls' => 200,

    // Priority thresholds on the 0-100 score (see docs/PRIORITY_SCORING.md).
    'priority' => ['high' => 50, 'medium' => 30],
];
