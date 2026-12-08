<?php

namespace Tests\Unit\Domain\MarketData;

use App\Domain\MarketData\Services\QuarterlyExpiries;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Owner 8 Dec 2026: quarterly = current quarter; in its last month also the next; monthly = this month + next. */
class QuarterlyExpiriesTest extends TestCase
{
    private const LISTED = ['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29', '2027-01-05', '2027-01-25',
        '2027-02-23', '2027-03-02', '2027-03-30', '2027-06-29', '2027-09-28'];

    public function test_quarterly_in_the_quarters_first_months_is_its_own_expiry(): void
    {
        $this->assertSame(['2027-03-30'], QuarterlyExpiries::pick(self::LISTED, CarbonImmutable::parse('2027-01-10')));
        $this->assertSame(['2027-03-30'], QuarterlyExpiries::pick(self::LISTED, CarbonImmutable::parse('2027-02-27')));
    }

    public function test_quarterly_in_the_quarters_last_month_adds_the_next_quarter(): void
    {
        $this->assertSame(['2027-03-30', '2027-06-29'], QuarterlyExpiries::pick(self::LISTED, CarbonImmutable::parse('2027-03-01')));
        $this->assertSame(['2026-12-29', '2027-03-30'], QuarterlyExpiries::pick(self::LISTED, CarbonImmutable::parse('2026-12-08')));
        // after the March expiry passes, only June remains
        $this->assertSame(['2027-06-29'], QuarterlyExpiries::pick(self::LISTED, CarbonImmutable::parse('2027-03-31')));
    }

    public function test_monthly_is_this_month_and_next(): void
    {
        $this->assertSame(['2026-12-29', '2027-01-25'], QuarterlyExpiries::monthly(self::LISTED, CarbonImmutable::parse('2026-12-08')));
        $this->assertSame(['2027-01-25'], QuarterlyExpiries::monthly(self::LISTED, CarbonImmutable::parse('2026-12-30')));  // Dec's has passed
        $this->assertSame(['2027-02-23', '2027-03-30'], QuarterlyExpiries::monthly(self::LISTED, CarbonImmutable::parse('2027-02-01')));
    }
}
