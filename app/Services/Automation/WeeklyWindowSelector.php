<?php

namespace App\Services\Automation;

use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\DateRangeValidator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * Chooses the INTENDED comparison windows for a scheduled run, from the schedule alone (never from "what data looks present").
 *
 * friday_thursday (default): the latest Friday-to-Thursday week that ended strictly before the scheduled calendar date
 *   (scheduling timezone), compared with the Friday-to-Thursday week before it.
 *   Monday 2026-12-07 -> 2026-11-27..2026-12-03 vs 2026-11-20..2026-11-26.
 * monday_sunday: same idea with Monday-to-Sunday weeks.
 * latest_final: the latest final 7 days vs the 7 before (reporting-date based).
 *
 * Whether Search Console has FINALISED those dates is a separate question (see finalityProblem()): GSC reports in
 * Pacific Time and lags, independent of the scheduling timezone.
 */
final class WeeklyWindowSelector
{
    public static function periodsFor(CarbonImmutable $slot, string $method): ComparisonPeriods
    {
        $days = (int) config('gsc.period_days');

        if ($method === 'latest_final') {
            return ComparisonPeriods::latestComplete($slot);
        }
        $endWeekday = match ($method) {
            'friday_thursday' => CarbonInterface::THURSDAY,
            'monday_sunday' => CarbonInterface::SUNDAY,
            default => throw new InvalidArgumentException("Unknown comparison method '{$method}'."),
        };

        // Calendar arithmetic on the scheduling-timezone date, done in UTC midnight so DST can never shift a date.
        $date = CarbonImmutable::create($slot->year, $slot->month, $slot->day, 0, 0, 0, 'UTC');
        $end = $date->subDay();
        while ($end->dayOfWeek !== $endWeekday) {
            $end = $end->subDay();
        }
        $start = $end->subDays($days - 1);
        $prevEnd = $start->subDay();

        return new ComparisonPeriods($start->toDateString(), $end->toDateString(), $prevEnd->subDays($days - 1)->toDateString(), $prevEnd->toDateString());
    }

    /**
     * Whether the CURRENT period's last date is final in Search Console terms (reporting timezone minus lag).
     * The previous period ends earlier, so it is final whenever the current one is.
     *
     * @return array{reason:string,available_at:CarbonImmutable}|null null when final
     */
    public static function finalityProblem(ComparisonPeriods $p, ?CarbonImmutable $now = null): ?array
    {
        $final = DateRangeValidator::latestFinalDate($now);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $p->currentEnd, config('gsc.reporting_timezone'));
        if ($end->lte($final)) {
            return null;
        }
        $availableAt = $end->addDays((int) config('gsc.min_lag_days'))->startOfDay();

        return [
            'reason' => "Search Console data up to {$p->currentEnd} is not final yet (latest final reporting date: {$final->toDateString()}, reporting timezone ".config('gsc.reporting_timezone').'). Expected from '.$availableAt->setTimezone(config('app.timezone'))->format('D j M Y H:i').' '.config('app.timezone').'.',
            'available_at' => $availableAt,
        ];
    }
}
