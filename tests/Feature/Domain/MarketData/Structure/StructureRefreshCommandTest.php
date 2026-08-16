<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\MarketData\Structure\Models\StructureFact;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\TestCase;

/**
 * structure:refresh keeps the fact store caught up with the candle feed. The load-bearing property is
 * IDEMPOTENCY: because it derives the full series (stable ordinal index → stable FactId), running it
 * repeatedly must not duplicate facts — that is why it uses the full series, not a sliding window.
 */
class StructureRefreshCommandTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalInstrument;

    /**
     * A clean V in the lows → a confirmed swing low at the trough.
     *
     * Seeded at the CANONICAL m1 grain and left to derive: `instrument_bars` stores one grain, and
     * m15 is a projection of it. Each intended m15 bar is written as 15 contiguous minutes whose
     * first open, last close and extremes reproduce it exactly, so the derived series is the same V
     * the detector used to be handed directly.
     */
    private function seedSwing(string $symbol): void
    {
        $id = $this->seedCanonicalInstrument($symbol)->id;
        $lows = [110, 108, 106, 104, 102, 101, 100.5, 100, 100.5, 101, 102, 104, 106, 108, 110];
        $t = CarbonImmutable::parse('2026-07-01 09:15:00');

        foreach ($lows as $i => $low) {
            $this->seedM15AsMinutes($id, $t->addMinutes(15 * $i), $low + 1, $low + 2, $low, $low + 1);
        }
    }

    /** One intended m15 bar, written as the 15 canonical minutes it is derived from. */
    private function seedM15AsMinutes(int $instrumentId, CarbonImmutable $start, float $open, float $high, float $low, float $close): void
    {
        for ($m = 0; $m < 15; $m++) {
            $first = $m === 0;
            $last = $m === 14;

            DB::table('instrument_bars')->insert([
                'instrument_id' => $instrumentId,
                'granularity' => 'm1',
                'ts_utc' => $start->addMinutes($m)->format('Y-m-d H:i:s'),
                'open' => $first ? $open : $close,
                // The extremes ride on the first minute; the rest stay inside them so the group's
                // max/min are exactly the intended high/low.
                'high' => $first ? $high : $close,
                'low' => $first ? $low : $close,
                'close' => $last ? $close : $close,
                'volume' => 0,
                'provider' => 'test',
                'grade' => 0,
                'revision' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function test_it_derives_structure_facts_for_the_given_symbol(): void
    {
        $this->seedSwing('TSTREFRESH');

        $this->artisan('structure:refresh', ['--symbols' => 'TSTREFRESH', '--timeframes' => 'm15'])
            ->assertSuccessful();

        $this->assertGreaterThan(
            0,
            StructureFact::where('symbol', 'TSTREFRESH')->where('timeframe', 'm15')->where('fact_type', 'swing.low')->count(),
            'expected a swing.low fact from the seeded V'
        );
    }

    public function test_it_is_idempotent_no_duplicate_facts_on_re_run(): void
    {
        $this->seedSwing('TSTREFRESH');

        $this->artisan('structure:refresh', ['--symbols' => 'TSTREFRESH', '--timeframes' => 'm15'])->assertSuccessful();
        $after1 = StructureFact::where('symbol', 'TSTREFRESH')->count();

        $this->artisan('structure:refresh', ['--symbols' => 'TSTREFRESH', '--timeframes' => 'm15'])->assertSuccessful();
        $after2 = StructureFact::where('symbol', 'TSTREFRESH')->count();

        $this->assertGreaterThan(0, $after1);
        $this->assertSame($after1, $after2, 'full-series re-run must not create duplicate facts');
    }

    public function test_it_skips_a_symbol_with_no_candles_without_failing(): void
    {
        $this->artisan('structure:refresh', ['--symbols' => 'NOCANDLES', '--timeframes' => 'm15'])
            ->expectsOutputToContain('1 skipped (no candles)')
            ->assertSuccessful();

        $this->assertSame(0, StructureFact::where('symbol', 'NOCANDLES')->count());
    }

    public function test_it_defaults_symbols_to_the_capture_watch_set(): void
    {
        config()->set('marketdata.capture.underlyings', [['name' => 'TSTREFRESH']]);
        config()->set('marketdata.structure.symbols', []);
        $this->seedSwing('TSTREFRESH');

        // No --symbols → falls back to the watch set (TSTREFRESH), so facts appear.
        $this->artisan('structure:refresh', ['--timeframes' => 'm15'])->assertSuccessful();

        $this->assertGreaterThan(0, StructureFact::where('symbol', 'TSTREFRESH')->count());
    }
}
