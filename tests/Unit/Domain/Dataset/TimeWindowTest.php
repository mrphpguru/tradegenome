<?php

namespace Tests\Unit\Domain\Dataset;

use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

class TimeWindowTest extends TestCase
{
    public function test_rejects_an_inverted_window(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TimeWindow(
            CarbonImmutable::parse('2026-06-12 10:00'),
            CarbonImmutable::parse('2026-06-12 09:00'),
            Granularity::M5,
        );
    }

    public function test_contains_is_inclusive_of_both_bounds(): void
    {
        $window = new TimeWindow(
            CarbonImmutable::parse('2026-06-12 09:00'),
            CarbonImmutable::parse('2026-06-12 10:30'),
            Granularity::M5,
        );

        $this->assertTrue($window->contains(CarbonImmutable::parse('2026-06-12 09:00')));   // lower bound
        $this->assertTrue($window->contains(CarbonImmutable::parse('2026-06-12 10:30')));   // upper bound
        $this->assertTrue($window->contains(CarbonImmutable::parse('2026-06-12 09:45')));
        $this->assertFalse($window->contains(CarbonImmutable::parse('2026-06-12 08:59')));
        $this->assertFalse($window->contains(CarbonImmutable::parse('2026-06-12 10:31')));

        $this->assertSame(90, $window->durationMinutes());
    }
}
