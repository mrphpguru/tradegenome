<?php

namespace Tests\Feature\Domain\MarketData\Structure;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * structure:refresh keeps the fact store caught up with the candle feed. The load-bearing property is
 * IDEMPOTENCY: because it derives the full series (stable ordinal index → stable FactId), running it
 * repeatedly must not duplicate facts — that is why it uses the full series, not a sliding window.
 */
class StructureRefreshCommandTest extends TestCase
{
    use RefreshDatabase;

    /** A clean V in the lows → a confirmed swing low at the trough. */
    private function seedSwing(string $symbol): void
    {
        $lows = [110, 108, 106, 104, 102, 101, 100.5, 100, 100.5, 101, 102, 104, 106, 108, 110];
        $t = CarbonImmutable::parse('2026-07-01 09:15:00');
        foreach ($lows as $i => $low) {
            MarketCandle::create([
                'instrument' => $symbol, 'segment' => 'nse', 'source' => 'test', 'granularity' => 'm15',
                'ts' => $t->addMinutes(15 * $i),
                'open' => $low + 1, 'high' => $low + 2, 'low' => $low, 'close' => $low + 1, 'volume' => 0,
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
