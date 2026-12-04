<?php

namespace App\Services\Analysis;

/**
 * Deterministic current-vs-previous comparison (PHP only, never AI).
 *
 *  CTR (%)                 = clicks / impressions * 100
 *  Percentage change (%)   = (current - previous) / previous * 100   (null when previous is 0 / missing)
 *  CTR change              = current CTR (%) - previous CTR (%)       (percentage points)
 *  Position change         = current position - previous position     (negative = improvement: lower is better)
 *
 * Inputs are the stored source values (clicks, impressions, position; ctr fraction optional). Row-level
 * CTR/position are never averaged here: callers pass property-level rows for totals.
 * Values are never rounded here - only formatting rounds. No INF/NaN is ever returned.
 */
final class Comparison
{
    /** Position differences smaller than this are reported as "unchanged" (display noise, not a real movement). */
    public const POSITION_EPSILON = 0.05;

    /**
     * @param  array{clicks:?numeric,impressions:?numeric,position:?numeric}|null  $current   null = no row returned
     * @param  array{clicks:?numeric,impressions:?numeric,position:?numeric}|null  $previous
     */
    public static function compare(?array $current, ?array $previous): array
    {
        $cur = self::normalise($current);
        $prev = self::normalise($previous);

        $changes = [
            'clicks_abs' => self::abs($cur['clicks'], $prev['clicks']),
            'clicks_pct' => self::pct($cur['clicks'], $prev['clicks']),
            'impressions_abs' => self::abs($cur['impressions'], $prev['impressions']),
            'impressions_pct' => self::pct($cur['impressions'], $prev['impressions']),
            'ctr_pp' => self::abs($cur['ctr_pct'], $prev['ctr_pct']),
            'position_change' => self::abs($cur['position'], $prev['position']),
        ];
        $changes['position_direction'] = self::positionDirection($changes['position_change']);

        return [
            'current' => $cur,
            'previous' => $prev,
            'changes' => $changes,
            'state' => self::state($cur, $prev),
        ];
    }

    public static function ctrPct(?float $clicks, ?float $impressions): ?float
    {
        if ($clicks === null || $impressions === null || $impressions <= 0) {
            return null;
        }

        return $clicks / $impressions * 100;
    }

    /** (current - previous) / previous * 100, or null when it is not defined (never INF / misleading). */
    public static function pct(?float $current, ?float $previous): ?float
    {
        if ($current === null || $previous === null || $previous == 0.0) {
            return null;
        }

        return ($current - $previous) / $previous * 100;
    }

    public static function abs(?float $current, ?float $previous): ?float
    {
        return ($current === null || $previous === null) ? null : $current - $previous;
    }

    public static function positionDirection(?float $change): string
    {
        if ($change === null) {
            return 'unknown';
        }
        if (abs($change) < self::POSITION_EPSILON) {
            return 'unchanged';
        }

        return $change < 0 ? 'improved' : 'declined';
    }

    /**
     * normal       both periods have rows and previous > 0 so percentages are defined
     * new          current activity, previous missing or zero  -> percentage undefined
     * no_current   previous has activity but no current row was returned (NOT a confirmed zero)
     * no_previous  current row but previous row was not returned
     * inactive     both periods have no activity / no rows
     */
    private static function state(array $cur, array $prev): string
    {
        $curRow = $cur['present'];
        $prevRow = $prev['present'];
        if (! $curRow && ! $prevRow) {
            return 'inactive';
        }
        if (! $curRow) {
            return 'no_current';
        }
        if (! $prevRow) {
            return 'no_previous';
        }
        if (($prev['impressions'] ?? 0) == 0 && ($prev['clicks'] ?? 0) == 0) {
            return ($cur['impressions'] ?? 0) > 0 || ($cur['clicks'] ?? 0) > 0 ? 'new' : 'inactive';
        }

        return 'normal';
    }

    private static function normalise(?array $row): array
    {
        if ($row === null || ($row['clicks'] ?? null) === null && ($row['impressions'] ?? null) === null) {
            return ['present' => false, 'clicks' => null, 'impressions' => null, 'ctr_pct' => null, 'position' => null];
        }
        $clicks = isset($row['clicks']) ? (float) $row['clicks'] : null;
        $impr = isset($row['impressions']) ? (float) $row['impressions'] : null;

        return [
            'present' => true,
            'clicks' => $clicks,
            'impressions' => $impr,
            'ctr_pct' => self::ctrPct($clicks, $impr),
            'position' => isset($row['position']) ? (float) $row['position'] : null,
        ];
    }
}
