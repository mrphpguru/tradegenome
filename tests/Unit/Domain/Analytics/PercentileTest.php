<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Support\Percentile;
use Tests\TestCase;

class PercentileTest extends TestCase
{
    public function test_empty_input_returns_null(): void
    {
        $this->assertNull(Percentile::compute([], 0.5));
        $this->assertNull(Percentile::median([]));
    }

    public function test_single_value_returns_that_value(): void
    {
        $this->assertSame(42.0, Percentile::compute([42], 0.5));
        $this->assertSame(42.0, Percentile::compute([42], 0.0));
        $this->assertSame(42.0, Percentile::compute([42], 1.0));
    }

    public function test_median_of_known_set(): void
    {
        // Median of [1,2,3,4,5] is 3
        $this->assertSame(3.0, Percentile::median([1, 2, 3, 4, 5]));

        // Median of [1,2,3,4] is 2.5 (linear interpolation)
        $this->assertSame(2.5, Percentile::median([1, 2, 3, 4]));
    }

    public function test_quartiles(): void
    {
        $values = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10];
        // p25 for n=10 → rank 2.25 → 3 + 0.25*(4-3) = 3.25
        $this->assertSame(3.25, Percentile::compute($values, 0.25));
        // p75 → rank 6.75 → 7 + 0.75*(8-7) = 7.75
        $this->assertSame(7.75, Percentile::compute($values, 0.75));
    }

    public function test_unsorted_input_is_handled(): void
    {
        $this->assertSame(3.0, Percentile::median([5, 1, 3, 4, 2]));
    }

    public function test_invalid_percentile_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Percentile::compute([1, 2, 3], 1.5);
    }

    public function test_is_deterministic(): void
    {
        $values = [3.4, 1.2, 9.9, 2.1, 7.7];
        $first  = Percentile::median($values);
        $second = Percentile::median($values);
        $third  = Percentile::median($values);
        $this->assertSame($first, $second);
        $this->assertSame($second, $third);
    }
}
