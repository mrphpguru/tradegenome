<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Models\OptionChainPatternOccurrence;
use App\Domain\MarketData\Services\OptionChainMigration;
use App\Domain\MarketData\Services\PatternDetection;
use App\Domain\MarketData\Services\PatternStats;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PatternDetectionTest extends TestCase
{
    use RefreshDatabase;

    private function capture(string $time, float $atm, array $strikes): OptionChainCapture
    {
        $c = OptionChainCapture::create([
            'underlying' => 'TIDX', 'exchange' => 'nse_fo', 'expiry_date' => '2026-06-25',
            'captured_at' => CarbonImmutable::parse("2026-06-11 {$time}", 'Asia/Kolkata')->setTimezone('UTC'),
            'future_ref' => $atm, 'atm_strike' => $atm, 'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);
        $c->strikes()->createMany($strikes);

        return $c->load('strikes');
    }

    public function test_detects_and_records_patterns_with_forward_outcome(): void
    {
        $open = $this->capture('09:15', 100, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 300],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 150],
            ['strike' => 110, 'ce_oi' => 300, 'pe_oi' => 80],
        ]);
        OptionChainDailyBaseline::create([
            'instrument' => 'TIDX', 'trade_date' => '2026-06-11', 'capture_id' => $open->id,
            'opening_spot' => 100, 'opening_atm' => 100, 'opening_pcr' => 1.07, 'captured_at' => $open->captured_at,
        ]);
        $mid = $this->capture('10:00', 110, [
            ['strike' => 90, 'ce_oi' => 50, 'pe_oi' => 350],
            ['strike' => 100, 'ce_oi' => 100, 'pe_oi' => 250],
            ['strike' => 110, 'ce_oi' => 150, 'pe_oi' => 200],
        ]);
        $this->capture('15:30', 112, [ // close +1.8% from mid (110) — bullish patterns Correct
            ['strike' => 110, 'ce_oi' => 150, 'pe_oi' => 200],
        ]);

        $migration = new OptionChainMigration;
        $view = $migration->asOf('TIDX', $mid->id);
        $detection = app(PatternDetection::class);

        $recorded = $detection->record('TIDX', $mid, $view);
        $this->assertGreaterThan(0, $recorded);

        $putWriting = OptionChainPatternOccurrence::where('pattern_name', 'Put Writing Dominant')->where('capture_id', $mid->id)->first();
        $this->assertNotNull($putWriting);
        $this->assertSame('bull', $putWriting->direction);
        $this->assertSame('Correct', $putWriting->result);          // bull, price rose to close
        $this->assertEqualsWithDelta(1.82, (float) $putWriting->ret_close, 0.01);

        // Idempotent re-run updates, doesn't duplicate.
        $detection->record('TIDX', $mid, $view);
        $this->assertSame($recorded, OptionChainPatternOccurrence::where('capture_id', $mid->id)->count());

        $stats = app(PatternStats::class)->summary('TIDX')->firstWhere('name', 'Put Writing Dominant');
        $this->assertSame(1, $stats['occurrences']);
        $this->assertSame(100, $stats['winClose']);
    }
}
