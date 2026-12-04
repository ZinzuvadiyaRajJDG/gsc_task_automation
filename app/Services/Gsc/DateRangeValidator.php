<?php

namespace App\Services\Gsc;

use Carbon\CarbonImmutable;

/**
 * Validates a comparison. All checks are in GSC reporting dates (Pacific Time), independent of the
 * app/scheduling timezone. A period is "complete" only if it ends on or before the latest finalised
 * reporting date (today in PT minus the configured lag).
 */
class DateRangeValidator
{
    /** Search Console keeps roughly 16 months of data. */
    private const MAX_HISTORY_MONTHS = 16;

    public static function reportingToday(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->setTimezone(config('gsc.reporting_timezone'))->startOfDay();
    }

    public static function latestFinalDate(?CarbonImmutable $now = null): CarbonImmutable
    {
        return self::reportingToday($now)->subDays((int) config('gsc.min_lag_days'));
    }

    /** @return array<string,string> field => message (empty when valid) */
    public function errors(ComparisonPeriods $p, ?CarbonImmutable $now = null): array
    {
        $errors = [];
        $parsed = [];
        foreach (['current_start' => $p->currentStart, 'current_end' => $p->currentEnd, 'previous_start' => $p->previousStart, 'previous_end' => $p->previousEnd] as $field => $value) {
            $d = $this->parse($value);
            if (! $d) {
                $errors[$field] = 'Enter a valid date (YYYY-MM-DD).';
            }
            $parsed[$field] = $d;
        }
        if ($errors) {
            return $errors;
        }

        [$cs, $ce, $ps, $pe] = [$parsed['current_start'], $parsed['current_end'], $parsed['previous_start'], $parsed['previous_end']];
        $days = (int) config('gsc.period_days');

        if ($ce->lt($cs)) {
            $errors['current_end'] = 'The current period end date is before its start date.';
        }
        if ($pe->lt($ps)) {
            $errors['previous_end'] = 'The previous period end date is before its start date.';
        }
        if ($errors) {
            return $errors;
        }

        $curLen = (int) $cs->diffInDays($ce) + 1;
        $prevLen = (int) $ps->diffInDays($pe) + 1;
        if ($curLen !== $days) {
            $errors['current_end'] = "The current period must be exactly {$days} days (selected: {$curLen}).";
        }
        if ($prevLen !== $days) {
            $errors['previous_end'] = "The previous period must be exactly {$days} days (selected: {$prevLen}).";
        }
        if ($curLen !== $prevLen && $curLen === $days) {
            $errors['previous_end'] ??= 'The two periods must have equal length.';
        }

        // Overlap: ranges intersect unless one ends before the other starts.
        if (! ($pe->lt($cs) || $ce->lt($ps))) {
            $errors['previous_start'] = 'The periods overlap. The previous period must end before the current period starts.';
        } elseif ($ce->lt($ps)) {
            $errors['previous_start'] = 'The previous period must come before the current period.';
        }

        $today = self::reportingToday($now);
        $final = self::latestFinalDate($now);
        if ($ce->gt($today)) {
            $errors['current_end'] = 'Future dates are not allowed (reporting timezone '.config('gsc.reporting_timezone').').';
        } elseif ($ce->gt($final)) {
            $errors['current_end'] = 'Search Console data is not final for this date yet. The latest complete date is '.$final->toDateString().'.';
        }

        if ($ps->lt($today->subMonths(self::MAX_HISTORY_MONTHS))) {
            $errors['previous_start'] = 'Search Console only keeps about 16 months of data; this start date is too old.';
        }

        return $errors;
    }

    private function parse(string $value): ?CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $d = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $d && $d->format('Y-m-d') === $value ? $d : null;
    }
}
