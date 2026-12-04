<?php

namespace Tests\Unit;

use App\Services\Analysis\Comparison;
use PHPUnit\Framework\TestCase;

/** Step 13: every expected number below is worked out by hand, independently of the implementation. */
class ComparisonTest extends TestCase
{
    public function test_normal_values_match_hand_calculation(): void
    {
        // CTR: 80/2000 = 4.0% ; 100/2500 = 4.0%. Clicks -20 = -20%. Impressions -500 = -20%. Position 5 vs 4 = +1 (worse).
        $r = Comparison::compare(['clicks' => 80, 'impressions' => 2000, 'position' => 5.0], ['clicks' => 100, 'impressions' => 2500, 'position' => 4.0]);
        $this->assertSame('normal', $r['state']);
        $this->assertEqualsWithDelta(4.0, $r['current']['ctr_pct'], 1e-12);
        $this->assertEqualsWithDelta(4.0, $r['previous']['ctr_pct'], 1e-12);
        $this->assertEqualsWithDelta(-20.0, $r['changes']['clicks_abs'], 1e-12);
        $this->assertEqualsWithDelta(-20.0, $r['changes']['clicks_pct'], 1e-9);
        $this->assertEqualsWithDelta(-500.0, $r['changes']['impressions_abs'], 1e-12);
        $this->assertEqualsWithDelta(-20.0, $r['changes']['impressions_pct'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $r['changes']['ctr_pp'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $r['changes']['position_change'], 1e-12);
        $this->assertSame('declined', $r['changes']['position_direction']);
    }

    public function test_ctr_percentage_point_change_uses_percent_units(): void
    {
        // 30/1000 = 3.0% ; 20/1000 = 2.0% -> +1.0 percentage point (not +50%, not 0.01).
        $r = Comparison::compare(['clicks' => 30, 'impressions' => 1000, 'position' => 3], ['clicks' => 20, 'impressions' => 1000, 'position' => 3]);
        $this->assertEqualsWithDelta(1.0, $r['changes']['ctr_pp'], 1e-9);
        $this->assertEqualsWithDelta(50.0, $r['changes']['clicks_pct'], 1e-9);
    }

    public function test_position_direction_lower_is_better_with_epsilon(): void
    {
        $this->assertSame('improved', Comparison::compare(['clicks' => 1, 'impressions' => 10, 'position' => 3.0], ['clicks' => 1, 'impressions' => 10, 'position' => 8.5])['changes']['position_direction']);
        $this->assertSame('unchanged', Comparison::compare(['clicks' => 1, 'impressions' => 10, 'position' => 3.01], ['clicks' => 1, 'impressions' => 10, 'position' => 3.0])['changes']['position_direction']);
        $this->assertSame('unknown', Comparison::positionDirection(null));
    }

    public function test_zero_previous_never_produces_infinite_or_misleading_percentages(): void
    {
        $r = Comparison::compare(['clicks' => 10, 'impressions' => 100, 'position' => 2], ['clicks' => 0, 'impressions' => 0, 'position' => 0]);
        $this->assertSame('new', $r['state']);
        $this->assertNull($r['changes']['clicks_pct']);
        $this->assertNull($r['changes']['impressions_pct']);
        $this->assertNull($r['previous']['ctr_pct'], 'CTR undefined when impressions are 0');
        $this->assertNull($r['changes']['ctr_pp']);
        $this->assertEqualsWithDelta(10.0, $r['changes']['clicks_abs'], 1e-12);
        $this->assertNull(Comparison::pct(5.0, 0.0));
        $this->assertNull(Comparison::ctrPct(5.0, 0.0));
    }

    public function test_missing_rows_are_not_treated_as_zero(): void
    {
        $noCurrent = Comparison::compare(null, ['clicks' => 20, 'impressions' => 300, 'position' => 4]);
        $this->assertSame('no_current', $noCurrent['state']);
        $this->assertNull($noCurrent['current']['clicks']);
        $this->assertNull($noCurrent['changes']['clicks_abs']);
        $this->assertNull($noCurrent['changes']['clicks_pct']);

        $noPrev = Comparison::compare(['clicks' => 5, 'impressions' => 60, 'position' => 9], null);
        $this->assertSame('no_previous', $noPrev['state']);
        $this->assertNull($noPrev['changes']['clicks_pct']);

        $this->assertSame('inactive', Comparison::compare(null, null)['state']);
        $this->assertSame('inactive', Comparison::compare(['clicks' => 0, 'impressions' => 0, 'position' => 0], ['clicks' => 0, 'impressions' => 0, 'position' => 0])['state']);
    }

    public function test_precision_is_preserved_and_nothing_is_rounded(): void
    {
        $r = Comparison::compare(['clicks' => 1, 'impressions' => 3, 'position' => 1.23456789], ['clicks' => 2, 'impressions' => 3, 'position' => 1.0]);
        $this->assertSame(1 / 3 * 100, $r['current']['ctr_pct']);
        $this->assertSame((1 - 2) / 2 * 100, $r['changes']['clicks_pct']);
        $this->assertSame(1.23456789 - 1.0, $r['changes']['position_change']);
    }

    public function test_property_level_values_are_not_averaged_from_rows(): void
    {
        // Property totals: 100 clicks / 4000 impr = 2.5%. A naive mean of two row CTRs (10% and 1%) would give 5.5% - wrong.
        $total = Comparison::compare(['clicks' => 100, 'impressions' => 4000, 'position' => 6.2], ['clicks' => 100, 'impressions' => 4000, 'position' => 6.2]);
        $this->assertEqualsWithDelta(2.5, $total['current']['ctr_pct'], 1e-12);
        $this->assertEqualsWithDelta(6.2, $total['current']['position'], 1e-12);
    }
}
