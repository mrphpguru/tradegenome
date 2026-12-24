<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Services\LabBacktestService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\MarketData\SeedsCanonicalInstrument;
use Tests\Support\MarketData\SeedsCanonicalBars;
use Tests\TestCase;

/**
 * Product Validation Finding #1 regression: the CLI (`strategy:backtest`) and the Lab UI both
 * execute through the single canonical {@see LabBacktestService} — there is no second pipeline
 * and no duplicated evaluator selection. Proves legacy, Process, and sequential-Process strategies
 * all run via the CLI and yield the same BacktestReport the service produces.
 */
class BacktestEntryPointParityTest extends TestCase
{
    use RefreshDatabase, SeedsCanonicalBars;
    use SeedsCanonicalInstrument;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCanonicalInstrument('NIFTY');
    }

    public function test_legacy_ruleset_strategy_matches_service_through_the_cli(): void
    {
        $this->seedClosesM1([10, 10, 10, 10, 10, 10, 10, 10, 10, 10, 15, 30, 31, 20, 19]); // ema2 warm from idx9 (library)
        $strategy = $this->emaStrategy();

        $service = app(LabBacktestService::class)->run(
            $strategy->fresh(), CarbonImmutable::parse('2026-05-14'), CarbonImmutable::parse('2026-05-15'),
            Granularity::M1, 100000, new CostModel,
        );
        $this->assertNotNull($service);
        $this->assertGreaterThanOrEqual(1, $service->report->tradeCount);

        $code = Artisan::call('strategy:backtest', [
            'strategy' => 'EMA2', '--from' => '2026-05-14', '--to' => '2026-05-15', '--granularity' => 'm1',
        ]);
        $out = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertSame($service->report->tradeCount, $this->parseTrades($out));
        $this->assertStringContainsString('avg '.$service->report->avgReturnPct, $out);
    }

    public function test_sequential_process_strategy_executes_through_the_cli(): void
    {
        // This is the Strategy #12 shape: sequential Process strategy with an empty legacy ruleset.
        // Before Finding #1's fix the CLI threw "Ruleset has no entry block"; now it runs.
        $this->seedSequentialM5();
        $strategy = $this->sequentialStrategy();

        $service = app(LabBacktestService::class)->run(
            $strategy->fresh(), CarbonImmutable::parse('2026-05-14'), CarbonImmutable::parse('2026-05-15'),
            Granularity::M5, 100000, new CostModel,
        );
        $this->assertSame(1, $service->report->tradeCount);
        $this->assertSame(80.0, $service->report->outcomes[0]->exitPrice);

        $code = Artisan::call('strategy:backtest', [
            'strategy' => $strategy->name, '--from' => '2026-05-14', '--to' => '2026-05-15',
            '--granularity' => 'm5', '--trades' => true,
        ]);
        $out = Artisan::output();

        $this->assertSame(0, $code);                              // no "Ruleset has no entry block"
        $this->assertSame(1, $this->parseTrades($out));           // sequential strategy runs via CLI
        $this->assertStringContainsString('80.00', $out);         // identical trade detail to the service
    }

    private function parseTrades(string $output): int
    {
        preg_match('/Trades:\s+(\d+)/', $output, $m);

        return (int) ($m[1] ?? -1);
    }

    /** @param float[] $closes */
    private function seedClosesM1(array $closes): void
    {
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($closes as $c) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm1', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $c, 'high' => $c, 'low' => $c, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinute();
        }
    }

    private function seedSequentialM5(): void
    {
        $rows = [[100, 100, 100, 100], [101, 101, 101, 101], [104, 108, 104, 106], [106, 106, 100, 101], [100, 102, 78, 82]];
        $ts = CarbonImmutable::parse('2026-05-14 09:15:00');
        foreach ($rows as [$o, $h, $l, $c]) {
            $this->canonicalBarFromLegacyRow([
                'instrument' => 'NIFTY', 'segment' => 'nse_fo', 'source' => 'smartapi_historical',
                'granularity' => 'm5', 'contract_expiry' => '',
                'ts' => $ts, 'open' => $o, 'high' => $h, 'low' => $l, 'close' => $c, 'volume' => 1000,
            ]);
            $ts = $ts->addMinutes(5);
        }
    }

    private function emaStrategy(): StrategyDefinition
    {
        return StrategyDefinition::create([
            'name' => 'EMA2', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm1', 'created_by' => null,
            'ruleset' => [
                'indicators' => ['ema2' => ['fn' => 'ema', 'input' => 'close', 'period' => 2]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema2']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema2']]]],
            ],
        ]);
    }

    private function sequentialStrategy(): StrategyDefinition
    {
        $process = new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 100]]]),
                ProcessStep::mark('rej', ['all' => [['left' => 'high', 'op' => 'gt', 'right' => 105]]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
                ]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 3]]),
            ],
        );

        return StrategyDefinition::create([
            'name' => 'Rejection Short (NIFTY m5)', 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5',
            'created_by' => null, 'ruleset' => [], 'process_json' => $process->toArray(),
        ]);
    }
}
