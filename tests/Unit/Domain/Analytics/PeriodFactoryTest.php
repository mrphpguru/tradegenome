<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Support\PeriodFactory;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class PeriodFactoryTest extends TestCase
{
    private PeriodFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory = new PeriodFactory;
    }

    public function test_today_is_anchored_in_user_timezone(): void
    {
        // Reference instant: 2026-05-10 18:30 UTC.
        // In Asia/Kolkata (UTC+5:30), that's 2026-05-11 00:00.
        $reference = CarbonImmutable::parse('2026-05-10 18:30:00', 'UTC');

        $period = $this->factory->today('Asia/Kolkata', $reference);

        $this->assertSame(PeriodGranularity::Day, $period->granularity);
        $this->assertSame('2026-05-11 00:00:00', $period->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-12 00:00:00', $period->end->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Kolkata', $period->start->timezone->getName());
    }

    public function test_this_week_starts_monday(): void
    {
        // Wednesday 2026-05-13 in Asia/Kolkata
        $reference = CarbonImmutable::parse('2026-05-13 12:00:00', 'Asia/Kolkata');

        $period = $this->factory->thisWeek('Asia/Kolkata', $reference);

        $this->assertSame(PeriodGranularity::Week, $period->granularity);
        $this->assertSame('2026-05-11', $period->start->format('Y-m-d')); // Monday
        $this->assertSame('2026-05-18', $period->end->format('Y-m-d'));   // following Monday
    }

    public function test_this_month_spans_first_to_first(): void
    {
        $reference = CarbonImmutable::parse('2026-05-15 10:00:00', 'Asia/Kolkata');

        $period = $this->factory->thisMonth('Asia/Kolkata', $reference);

        $this->assertSame(PeriodGranularity::Month, $period->granularity);
        $this->assertSame('2026-05-01 00:00:00', $period->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-01 00:00:00', $period->end->format('Y-m-d H:i:s'));
        $this->assertSame('May 2026', $period->label);
    }

    public function test_this_quarter_spans_three_months(): void
    {
        // Mid-May → Q2 (Apr 1 – Jul 1)
        $reference = CarbonImmutable::parse('2026-05-15 10:00:00', 'Asia/Kolkata');

        $period = $this->factory->thisQuarter('Asia/Kolkata', $reference);

        $this->assertSame(PeriodGranularity::Quarter, $period->granularity);
        $this->assertSame('2026-04-01 00:00:00', $period->start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-01 00:00:00', $period->end->format('Y-m-d H:i:s'));
        $this->assertSame('Q2 2026', $period->label);
    }

    public function test_last_n_days_is_full_days_ending_at_next_midnight(): void
    {
        // Tuesday 2026-05-12 at 15:00 local
        $reference = CarbonImmutable::parse('2026-05-12 15:00:00', 'Asia/Kolkata');

        $period = $this->factory->lastNDays(7, 'Asia/Kolkata', $reference);

        $this->assertSame(PeriodGranularity::Custom, $period->granularity);
        // end = Wed 2026-05-13 00:00 local
        $this->assertSame('2026-05-13 00:00:00', $period->end->format('Y-m-d H:i:s'));
        // start = end - 7d = Wed 2026-05-06 00:00 local
        $this->assertSame('2026-05-06 00:00:00', $period->start->format('Y-m-d H:i:s'));
    }

    public function test_period_contains_uses_half_open_window(): void
    {
        $period = $this->factory->today('Asia/Kolkata', CarbonImmutable::parse('2026-05-10 18:30:00', 'UTC'));

        // start instant inclusive
        $this->assertTrue($period->contains($period->start));
        // end instant exclusive
        $this->assertFalse($period->contains($period->end));
        // mid-window inclusive
        $this->assertTrue($period->contains($period->start->addHours(12)));
    }
}
