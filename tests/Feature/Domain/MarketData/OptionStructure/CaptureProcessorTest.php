<?php

namespace Tests\Feature\Domain\MarketData\OptionStructure;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\OptionStructure\Pipeline\CaptureProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The per-capture ordinal must be identical whether resolved incrementally (live) or by loop position
 * (backfill) — otherwise the two paths would diverge and dynamics/alignment would break. This locks
 * `resolveIndex` to "how many captures in this scope were confirmed before it", matching the backfill's
 * ordered loop position exactly. (The full process() chain is validated end-to-end on real captures.)
 */
class CaptureProcessorTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $underlying, string $expiry, string $ts): OptionChainCapture
    {
        return OptionChainCapture::create([
            'underlying' => $underlying, 'exchange' => 'NFO', 'expiry_date' => $expiry, 'captured_at' => $ts,
            'future_ref' => 22000, 'future_oi' => 0, 'atm_strike' => 22000, 'leg_count' => 0, 'status' => 'ok', 'source' => 'test',
        ]);
    }

    public function test_resolve_index_is_the_ordered_position_within_scope(): void
    {
        $processor = app(CaptureProcessor::class);

        $c0 = $this->capture('NIFTY', '2026-06-30', '2026-06-30 10:00:00');
        $c1 = $this->capture('NIFTY', '2026-06-30', '2026-06-30 10:05:00');
        $c2 = $this->capture('NIFTY', '2026-06-30', '2026-06-30 10:10:00');

        $this->assertSame(0, $processor->resolveIndex($c0));
        $this->assertSame(1, $processor->resolveIndex($c1));
        $this->assertSame(2, $processor->resolveIndex($c2));
    }

    public function test_index_is_scoped_by_underlying_and_expiry(): void
    {
        $processor = app(CaptureProcessor::class);

        $this->capture('NIFTY', '2026-06-30', '2026-06-30 10:00:00');
        $this->capture('BANKNIFTY', '2026-06-30', '2026-06-30 10:00:00');       // different underlying
        $this->capture('NIFTY', '2026-07-31', '2026-06-30 10:00:00');            // different expiry
        $other = $this->capture('NIFTY', '2026-06-30', '2026-06-30 10:05:00');

        // Only the one prior NIFTY/2026-06-30 capture counts.
        $this->assertSame(1, $processor->resolveIndex($other));
    }
}
