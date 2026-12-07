<?php

namespace Tests\Unit\Domain\MarketData;

use App\Domain\MarketData\Providers\AbstractChainCaptureProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** 7 Dec 2026: a stale re-issued contract row (an older load's token) must not leave the chain "partial". */
class NewestPerContractTest extends TestCase
{
    public function test_keeps_the_newest_row_per_strike_and_type(): void
    {
        $leg = fn (int $id, float $k, string $t, string $at) => (object) ['id' => $id, 'strike_price' => $k, 'option_type' => $t,
            'updated_at' => Carbon::parse($at)];
        $legs = new Collection([
            $leg(1, 84000, 'CE', '2026-06-07 13:14:21'),   // June load: no longer quoted
            $leg(2, 84000, 'CE', '2026-12-07 03:22:37'),   // today's load
            $leg(3, 84000, 'PE', '2026-12-07 03:22:42'),
            $leg(4, 84100.0, 'CE', '2026-12-07 03:22:40'),
        ]);

        $kept = AbstractChainCaptureProvider::newestPerContract($legs)->pluck('id')->sort()->values()->all();

        $this->assertSame([2, 3, 4], $kept);
    }

    public function test_a_board_without_duplicates_is_unchanged(): void
    {
        $legs = new Collection([(object) ['id' => 7, 'strike_price' => 100, 'option_type' => 'CE', 'updated_at' => null],
            (object) ['id' => 8, 'strike_price' => 100, 'option_type' => 'PE', 'updated_at' => null]]);

        $this->assertCount(2, AbstractChainCaptureProvider::newestPerContract($legs));
    }
}
