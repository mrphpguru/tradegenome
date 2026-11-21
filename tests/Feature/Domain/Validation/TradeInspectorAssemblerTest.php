<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\DTOs\TradeOutcome;
use App\Domain\Validation\Inspector\InspectableTrade;
use App\Domain\Validation\Inspector\TradeInspectorAssembler;
use App\Domain\Validation\Models\StrategyDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

class TradeInspectorAssemblerTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use \Tests\Support\MarketData\SeedsCanonicalInstrument;

    /** Seed a controlled NIFTY m1 path: flat warmup, entry, a +20 excursion, exit, then continuation. */
    private function seedPath(): CarbonImmutable
    {
        $this->seedCanonicalInstrument('NIFTY');
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        $entryTs = null;
        $rows = [];
        // 0..49 warmup @100, 50 entry @100, 51..57 rise (high→120), 58 exit close 110, 59..70 rise to 130
        for ($i = 0; $i <= 70; $i++) {
            $close = match (true) {
                $i <= 50 => 100.0,
                $i <= 57 => 100.0 + ($i - 50) * 2,   // up toward 114, highs higher
                $i === 58 => 110.0,                   // exit bar
                default => 110.0 + ($i - 58) * 2,     // post-exit continuation
            };
            $high = $i > 50 && $i <= 57 ? 120.0 : ($i >= 59 ? 130.0 : $close);
            $rows[] = ['close' => $close, 'high' => $high, 'low' => $close - 1, 'ts' => $ts];
            if ($i === 50) {
                $entryTs = $ts;
            }
            $ts = $ts->addMinute();
        }
        foreach ($rows as $r) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $r['ts'], 'open' => $r['close'], 'high' => $r['high'], 'low' => $r['low'],
                'close' => $r['close'], 'volume' => 1000,
            ]);
        }

        return $entryTs;
    }

    private function trade(CarbonImmutable $entryTs): InspectableTrade
    {
        $strategy = StrategyDefinition::create([
            'name' => 'EMA5', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'indicators' => ['ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema5']]]],
            ],
        ]);

        return new InspectableTrade(
            strategyId: $strategy->id, strategyName: 'EMA5', ruleset: $strategy->ruleset,
            instrument: 'NIFTY', granularity: 'm1', direction: Direction::Bull,
            entryAt: $entryTs, entryPrice: 100.0,
            exitAt: $entryTs->addMinutes(8), exitPrice: 108.0,   // bar 58
            exitReason: ExitKind::Signal, durationBars: 8,
            mfePct: 20.0, maePct: -1.0, entryQuantity: 1, legs: [], source: 'Backtest',
        );
    }

    public function test_assembles_capture_markers_postexit_and_explanation(): void
    {
        $entryTs = $this->seedPath();
        $v = app(TradeInspectorAssembler::class)->assemble($this->trade($entryTs));

        $this->assertNotNull($v);

        // Capture = realized 8 pts ÷ MFE 20 pts = 40%.
        $this->assertSame(20.0, $v->metrics['mfePts']);
        $this->assertSame(8.0, $v->metrics['realizedPts']);
        $this->assertSame(40, $v->metrics['capturePct']);

        // Winner that kept under half the move → exit-logic review area.
        $this->assertStringContainsString('Exit logic', (string) $v->assessment['reviewArea']);

        // Price kept running after the exit — post-exit panel sees it.
        $this->assertGreaterThan(0, $v->postExit['maxMovePts']);

        // Entry + final markers, one price overlay (EMA5), and a candle window.
        $this->assertCount(2, $v->chart['markers']);
        $this->assertSame('entry', $v->chart['markers'][0]['kind']);
        $this->assertCount(1, $v->chart['overlays']);
        $this->assertNotEmpty($v->chart['candles']);

        // Entry condition explained in trader terms, with actual values.
        $this->assertNotEmpty($v->entryExplain);
        $texts = implode(' | ', array_column($v->entryExplain, 'text'));
        $this->assertStringContainsString('CLOSE', $texts);
        $this->assertStringContainsString('EMA5', $texts);
        $this->assertNotNull($v->entryExplain[0]['detail']);   // "100.00 > 100.00"
    }

    public function test_process_strategy_overlays_its_indicators_on_the_chart(): void
    {
        $entryTs = $this->seedPath();

        // A builder (Process) strategy: indicators live in process_json, the flat ruleset is empty.
        $strategy = StrategyDefinition::create([
            'name' => 'Proc EMA', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [],
            'process_json' => [
                'direction' => 'bull', 'instrument' => 'NIFTY', 'timeframe' => 'm1',
                'indicators' => [['name' => 'ema5', 'fn' => 'ema', 'input' => 'close', 'period' => 5]],
                'steps' => [['kind' => 'enter_when', 'condition' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]], 'risk' => null, 'anchor' => null]],
            ],
        ]);

        $outcome = new TradeOutcome(Direction::Bull, $entryTs, 100.0, $entryTs->addMinutes(8), 108.0, 8.0, 20.0, -1.0, 8, ExitKind::Signal);
        $v = app(TradeInspectorAssembler::class)->assemble(InspectableTrade::fromBacktest($strategy, $outcome, [], null));

        $this->assertNotNull($v);
        // The EMA from process_json is now computed and drawn on the chart.
        $this->assertCount(1, $v->chart['overlays']);
        $this->assertSame('EMA5', $v->chart['overlays'][0]['name']);
        $this->assertNotEmpty($v->chart['overlays'][0]['points']);
        $this->assertNotEmpty($v->strategyState['rows']);   // its value at entry is shown too
    }
}
