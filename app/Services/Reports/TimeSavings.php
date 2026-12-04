<?php

namespace App\Services\Reports;

/**
 * Pilot time-saving arithmetic (Step 28). Values are entered by people; nothing is estimated or defaulted.
 *   saved = manual - AI-assisted        percent = saved / manual x 100
 * A missing manual or AI-assisted value (or a manual value of zero or less) yields null ("not enough data"), never 0%.
 */
class TimeSavings
{
    /** @return array{saved:?float,percent:?float} */
    public static function calculate(?float $manualMinutes, ?float $aiAssistedMinutes): array
    {
        if ($manualMinutes === null || $aiAssistedMinutes === null || $manualMinutes <= 0) {
            return ['saved' => null, 'percent' => null];
        }
        $saved = $manualMinutes - $aiAssistedMinutes;

        return ['saved' => round($saved, 2), 'percent' => round($saved / $manualMinutes * 100, 1)];
    }
}
