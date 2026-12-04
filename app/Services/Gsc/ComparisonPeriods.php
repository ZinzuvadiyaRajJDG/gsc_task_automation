<?php

namespace App\Services\Gsc;

use Carbon\CarbonImmutable;

/** Two comparable date windows (current vs previous), as plain Y-m-d dates in GSC reporting terms. */
final class ComparisonPeriods
{
    public function __construct(
        public readonly string $currentStart,
        public readonly string $currentEnd,
        public readonly string $previousStart,
        public readonly string $previousEnd,
    ) {}

    public static function fromArray(array $a): self
    {
        return new self((string) ($a['current_start'] ?? ''), (string) ($a['current_end'] ?? ''), (string) ($a['previous_start'] ?? ''), (string) ($a['previous_end'] ?? ''));
    }

    /** Latest finalised seven-day window and the window immediately before it. */
    public static function latestComplete(?CarbonImmutable $now = null): self
    {
        $days = (int) config('gsc.period_days');
        $end = DateRangeValidator::latestFinalDate($now);
        $curStart = $end->subDays($days - 1);
        $prevEnd = $curStart->subDay();

        return new self($curStart->toDateString(), $end->toDateString(), $prevEnd->subDays($days - 1)->toDateString(), $prevEnd->toDateString());
    }

    public function key(): string
    {
        return $this->currentStart.'_'.$this->currentEnd.'_'.$this->previousStart.'_'.$this->previousEnd;
    }

    public function toArray(): array
    {
        return [
            'current_start' => $this->currentStart, 'current_end' => $this->currentEnd,
            'previous_start' => $this->previousStart, 'previous_end' => $this->previousEnd,
        ];
    }

    /** @return array{current:array{0:string,1:string},previous:array{0:string,1:string}} */
    public function windows(): array
    {
        return ['current' => [$this->currentStart, $this->currentEnd], 'previous' => [$this->previousStart, $this->previousEnd]];
    }
}
