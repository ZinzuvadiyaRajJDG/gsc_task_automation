<?php

namespace Tests\Unit;

use App\Support\Format;
use PHPUnit\Framework\TestCase;

class FormatTest extends TestCase
{
    public function test_ctr_fraction_is_shown_as_percentage_without_changing_stored_value(): void
    {
        $this->assertSame('1.25%', Format::ctr(0.0125));
        $this->assertSame('—', Format::ctr(null));
    }

    public function test_pct_change_is_null_for_missing_or_zero_previous(): void
    {
        $this->assertNull(Format::pctChange(10, 0));
        $this->assertNull(Format::pctChange(10, null));
        $this->assertNull(Format::pctChange(null, 5));
        $this->assertEqualsWithDelta(-20.0, Format::pctChange(8, 10), 1e-9);
        $this->assertEqualsWithDelta(0.0, Format::pctChange(0, 5) + 100, 1e-9);
    }
}
