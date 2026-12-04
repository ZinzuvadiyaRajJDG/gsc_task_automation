<?php

namespace Tests\Unit;

use App\Services\Gsc\ComparisonPeriods;
use App\Services\Gsc\DateRangeValidator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DateRangeValidatorTest extends TestCase
{
    // "Now" = Friday 4 Dec 2026, 12:00 IST => 22:30 Thu 3 Dec PT. Latest final date (lag 2) = 2026-12-01.
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-12-04 12:00:00', 'Asia/Kolkata');
    }

    private function errors(string $cs, string $ce, string $ps, string $pe): array
    {
        return (new DateRangeValidator)->errors(new ComparisonPeriods($cs, $ce, $ps, $pe), $this->now());
    }

    public function test_the_brief_example_is_valid(): void
    {
        $this->assertSame([], $this->errors('2026-11-23', '2026-11-29', '2026-11-16', '2026-11-22'));
    }

    public function test_latest_final_date_uses_reporting_timezone_not_app_timezone(): void
    {
        $this->assertSame('2026-12-01', DateRangeValidator::latestFinalDate($this->now())->toDateString());
        // 00:30 IST on 5 Dec is still 4 Dec 11:00 PT the previous evening => same PT day logic.
        $early = CarbonImmutable::parse('2026-12-05 00:30:00', 'Asia/Kolkata');
        $this->assertSame('2026-12-02', DateRangeValidator::latestFinalDate($early)->toDateString());
    }

    #[DataProvider('invalid')]
    public function test_invalid_ranges_are_rejected(array $range, string $field, string $fragment): void
    {
        $errors = $this->errors(...$range);
        $this->assertArrayHasKey($field, $errors);
        $this->assertStringContainsString($fragment, $errors[$field]);
    }

    public static function invalid(): array
    {
        return [
            'bad format' => [['2026-13-40', '2026-11-29', '2026-11-16', '2026-11-22'], 'current_start', 'valid date'],
            'not a date' => [['abc', '2026-11-29', '2026-11-16', '2026-11-22'], 'current_start', 'valid date'],
            'end before start' => [['2026-11-29', '2026-11-23', '2026-11-16', '2026-11-22'], 'current_end', 'before its start'],
            'current too long' => [['2026-11-22', '2026-11-29', '2026-11-15', '2026-11-21'], 'current_end', 'exactly 7 days'],
            'previous too short' => [['2026-11-23', '2026-11-29', '2026-11-20', '2026-11-22'], 'previous_end', 'exactly 7 days'],
            'overlapping' => [['2026-11-23', '2026-11-29', '2026-11-20', '2026-11-26'], 'previous_start', 'overlap'],
            'previous after current' => [['2026-11-16', '2026-11-22', '2026-11-23', '2026-11-29'], 'previous_start', 'before the current'],
            'future' => [['2026-12-10', '2026-12-16', '2026-12-03', '2026-12-09'], 'current_end', 'Future dates'],
            'not final yet' => [['2026-11-26', '2026-12-02', '2026-11-19', '2026-11-25'], 'current_end', 'not final'],
            'too old' => [['2025-03-10', '2025-03-16', '2025-03-03', '2025-03-09'], 'previous_start', '16 months'],
        ];
    }

    public function test_boundary_latest_final_date_is_accepted_and_next_day_rejected(): void
    {
        $this->assertSame([], $this->errors('2026-11-25', '2026-12-01', '2026-11-18', '2026-11-24'));
        $this->assertArrayHasKey('current_end', $this->errors('2026-11-26', '2026-12-02', '2026-11-19', '2026-11-25'));
    }

    public function test_adjacent_periods_do_not_overlap(): void
    {
        $this->assertSame([], $this->errors('2026-11-23', '2026-11-29', '2026-11-16', '2026-11-22'));
    }

    public function test_leap_year_and_month_boundaries(): void
    {
        $now = CarbonImmutable::parse('2028-03-10 12:00:00', 'Asia/Kolkata');
        $v = new DateRangeValidator;
        $this->assertSame([], $v->errors(new ComparisonPeriods('2028-02-26', '2028-03-03', '2028-02-19', '2028-02-25'), $now));
        $this->assertArrayHasKey('previous_end', $v->errors(new ComparisonPeriods('2028-02-26', '2028-03-03', '2028-02-19', '2028-02-30'), $now));
    }

    public function test_latest_complete_default_is_two_adjacent_final_weeks(): void
    {
        $p = ComparisonPeriods::latestComplete($this->now());
        $this->assertSame(['2026-11-25', '2026-12-01', '2026-11-18', '2026-11-24'], [$p->currentStart, $p->currentEnd, $p->previousStart, $p->previousEnd]);
        $this->assertSame([], (new DateRangeValidator)->errors($p, $this->now()));
    }
}
