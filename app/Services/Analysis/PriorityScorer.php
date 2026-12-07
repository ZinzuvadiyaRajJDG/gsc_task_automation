<?php

namespace App\Services\Analysis;

/**
 * Deterministic priority scoring (0-100). Documented in docs/PRIORITY_SCORING.md.
 *
 *   score = 100 * reliability * (0.35 * impact + 0.25 * magnitude + 0.15 * position + 0.25 * importance)
 *
 *  impact      volume at stake, log-scaled: min(1, log10(1+v)/log10(1+scale))
 *              indexing_issue / markup_issue: the larger of the two periods' impressions (scale 5000)
 *              ranking_opportunity: current impressions (scale 5000) | page_decline: impressions lost (scale 5000)
 *              click_decline: clicks lost (scale 100) | low_ctr: current impressions (scale 5000) | growth: impressions gained (scale 5000)
 *  magnitude   indexing_issue / markup_issue: severity of the problem Google reports (0.6-1.0; hard errors such as 404, 5xx, robots.txt or noindex score 1.0)
 *              ranking_opportunity: closeness to the top 10 within the ranking range | page_decline: pct impression drop/100
 *              click_decline: pct decline/100 | low_ctr: shortfall below the CTR threshold | growth: pct growth/100 (all capped at 1)
 *  position    indexing_issue: whether impressions are already falling (down >= 20% 1.0, down 0.7, flat or up 0.3) | markup_issue: closeness to the top of the results (position 1-30)
 *              ranking_opportunity: momentum (improving 1.0, steady/unknown 0.5, worsening 0.3)
 *              page_decline: how far the average position fell (>=5 places 1.0, >=2 places 0.6, else 0.3)
 *              click_decline: how much the average position worsened (diagnostic only)
 *              low_ctr / growth: closer to the top of the target range = more actionable
 *  importance  1 when the URL (or the confirmed related page) is on the admin's business-critical list, else 0.
 *              NEVER inferred from URL text. Commercial value is not available from GSC and is not scored.
 *  reliability 1.0, or 0.8 when the source period is flagged incomplete.
 *
 * Priority: High >= config('seo.priority.high'), Medium >= config('seo.priority.medium'), else Low.
 * Tie-break (see sortKey): score desc, impact value desc, category order, entity asc - fully repeatable.
 * Gemini never sees or changes the score; it only receives the finished priority.
 */
class PriorityScorer
{
    public const WEIGHTS = ['impact' => 0.35, 'magnitude' => 0.25, 'position' => 0.15, 'importance' => 0.25];

    public const TYPE_ORDER = ['indexing_issue' => 0, 'markup_issue' => 1, 'page_decline' => 2, 'ranking_opportunity' => 3, 'click_decline' => 4, 'low_ctr' => 5, 'growing_impressions' => 6];

    public function score(array $opp, array $rules, bool $incomplete = false): array
    {
        $c = $opp['changes'];
        $cur = $opp['current_metrics'];
        $type = $opp['type'];

        switch ($type) {
            case 'indexing_issue':
                $value = max($cur['impressions'] ?? 0, $opp['previous_metrics']['impressions'] ?? 0);
                $impact = $this->logScale($value, 5000);
                $magnitude = min(1.0, max(0.0, (float) ($opp['evidence']['inspection']['severity'] ?? 0.5)));
                $pct = $c['impressions_pct'] ?? null;
                $position = $pct === null ? 0.5 : ($pct <= -20 ? 1.0 : ($pct < 0 ? 0.7 : 0.3));
                break;
            case 'markup_issue':
                $value = max($cur['impressions'] ?? 0, $opp['previous_metrics']['impressions'] ?? 0);
                $impact = $this->logScale($value, 5000);
                $magnitude = min(1.0, max(0.0, (float) ($opp['evidence']['inspection']['severity'] ?? 0.5)));
                $position = $this->rangeCloseness($cur['position'] ?? null, 1.0, 30.0);
                break;
            case 'ranking_opportunity':
                $value = $cur['impressions'] ?? 0;
                $impact = $this->logScale($value, 5000);
                $magnitude = $this->rangeCloseness($cur['position'] ?? null, (float) $rules['rank_position_min'], (float) $rules['rank_position_max']);
                $pc = $c['position_change'] ?? null;
                $position = $pc === null ? 0.5 : ($pc <= -0.5 ? 1.0 : ($pc < 0.5 ? 0.5 : 0.3));
                break;
            case 'page_decline':
                $value = max(0.0, -($c['impressions_abs'] ?? 0));
                $impact = $this->logScale($value, 5000);
                $magnitude = min(1.0, max(0.0, -($c['impressions_pct'] ?? 0) / 100));
                $pc = $c['position_change'] ?? null;
                $position = $pc === null ? 0.3 : ($pc >= 5 ? 1.0 : ($pc >= 2 ? 0.6 : 0.3));
                break;
            case 'click_decline':
                $value = max(0.0, -($c['clicks_abs'] ?? 0));
                $impact = $this->logScale($value, 100);
                $magnitude = min(1.0, max(0.0, -($c['clicks_pct'] ?? 0) / 100));
                $pc = $c['position_change'] ?? null;
                $position = $pc === null ? 0.3 : ($pc >= 2 ? 1.0 : ($pc > 0.5 ? 0.6 : 0.3));
                break;
            case 'low_ctr':
                $value = $cur['impressions'] ?? 0;
                $impact = $this->logScale($value, 5000);
                $max = (float) $rules['max_ctr_pct'];
                $magnitude = $max > 0 ? min(1.0, max(0.0, ($max - ($cur['ctr_pct'] ?? $max)) / $max)) : 0.0;
                $position = $this->positionPotential($cur['position'] ?? null, $rules);
                break;
            default: // growing_impressions
                $value = max(0.0, $c['impressions_abs'] ?? 0);
                $impact = $this->logScale($value, 5000);
                $magnitude = min(1.0, max(0.0, ($c['impressions_pct'] ?? 0) / 100));
                $position = $this->positionPotential($cur['position'] ?? null, $rules);
        }

        $critical = RuleSet::isCritical($rules, $opp['entity_type'] === 'page' ? $opp['entity'] : ($opp['related_page'] ?? null));
        $importance = $critical ? 1.0 : 0.0;
        $reliability = $incomplete ? 0.8 : 1.0;

        $raw = self::WEIGHTS['impact'] * $impact + self::WEIGHTS['magnitude'] * $magnitude + self::WEIGHTS['position'] * $position + self::WEIGHTS['importance'] * $importance;
        $score = round(100 * $reliability * $raw, 2);

        $priority = $score >= config('seo.priority.high') ? 'high' : ($score >= config('seo.priority.medium') ? 'medium' : 'low');

        $reason = sprintf(
            'Score %.1f/100 = reliability %.1f × (impact %.2f×%.2f + magnitude %.2f×%.2f + position %.2f×%.2f + importance %.0f×%.2f). %s%s',
            $score, $reliability, $impact, self::WEIGHTS['impact'], $magnitude, self::WEIGHTS['magnitude'], $position, self::WEIGHTS['position'], $importance, self::WEIGHTS['importance'],
            $critical ? 'URL is on the business-critical list. ' : 'URL is not marked business-critical (importance not inferred). ',
            $incomplete ? 'Source period flagged incomplete (reliability reduced).' : 'Source data complete.'
        );

        return [
            'priority' => $priority,
            'priority_score' => $score,
            'priority_reason' => $reason,
            'impact_value' => (float) $value,
            'components' => compact('impact', 'magnitude', 'position', 'importance', 'reliability'),
        ];
    }

    /** Stable ordering used for ranking and task selection. */
    public function sortKey(array $o): array
    {
        return [-$o['priority_score'], -$o['impact_value'], self::TYPE_ORDER[$o['type']] ?? 9, $o['entity']];
    }

    /** @param  array<int,array>  $opps */
    public function rank(array $opps): array
    {
        usort($opps, fn ($a, $b) => $this->sortKey($a) <=> $this->sortKey($b));
        foreach ($opps as $i => &$o) {
            $o['rank'] = $i + 1;
        }

        return $opps;
    }

    private function logScale(float $v, float $scale): float
    {
        return min(1.0, log10(1 + max(0.0, $v)) / log10(1 + $scale));
    }

    private function positionPotential(?float $pos, array $rules): float
    {
        return $this->rangeCloseness($pos, (float) $rules['position_min'], (float) $rules['position_max']);
    }

    /** 1.0 at the best end of the range, falling linearly towards 0 at the worst end. */
    private function rangeCloseness(?float $pos, float $min, float $max): float
    {
        if ($pos === null) {
            return 0.0;
        }
        $span = max(1.0, $max - $min + 1);

        return min(1.0, max(0.0, 1 - ($pos - $min) / $span));
    }
}
