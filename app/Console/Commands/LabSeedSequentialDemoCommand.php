<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Services\LabBacktestService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Seeds a complete SEQUENTIAL (discretionary) strategy for a user — a stored StrategyProcess that
 * runs through the Phase-2 state-machine evaluator — so the Strategy Lab shows a real
 * multi-step setup backtested and graded end to end. The running example: an EMA-5 rejection short
 * on NIFTY · m5 (extend above EMA → rejection candle → red break below it → short, structural stop,
 * 1:R target). Idempotent by (name, owner).
 */
class LabSeedSequentialDemoCommand extends Command
{
    protected $signature = 'lab:seed-sequential-demo {email : The owner the demo strategy belongs to}';

    protected $description = 'Seed a sequential (rejection-short) Process strategy + thesis so the state-machine evaluator is visible.';

    public function handle(LabBacktestService $service): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $process = new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            indicators: [['name' => 'ema5', 'fn' => 'ema', 'input' => 'close', 'period' => 5]],
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]]),       // extended above EMA5
                ProcessStep::mark('rej', ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 'open']]]),    // first rejection (red) candle
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],      // confirmation candle is red
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],   // and breaks the rejection low
                ]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 3]]),
            ],
            reset: ['all' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema5']]], // back below EMA5 → setup invalid
            timeoutBars: 6,
        );

        $strategy = StrategyDefinition::updateOrCreate(
            ['name' => 'Demo · EMA5 Rejection Short (NIFTY m5)', 'created_by' => $user->id],
            [
                'influencer_id' => null, 'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5',
                'style' => Style::Intraday, 'status' => StrategyStatus::Validated,
                'ruleset' => [], 'process_json' => $process->toArray(),
                'metadata_json' => ['thesis' => [
                    'summary' => 'Short the failure of an extension above EMA5: after price closes clear of EMA5, the first rejection (red) candle marks the level; a red candle breaking its low triggers the short.',
                    'best' => 'Fast intraday reversals off an over-extension',
                    'worst' => 'Strong trends that never give a rejection',
                ]],
            ],
        );

        if ($strategy->thesis === null) {
            StrategyThesis::record($strategy, $user, new StrategyThesisData(
                intent: ThesisIntent::OwnIdea,
                edgeThesis: EdgeThesis::MeanReversion,
                frequency: TradeFrequency::Scalping,
                holding: HoldingExpectation::Minutes,
                regime: new RegimeExpectation(works: [Regime::RangeBound], avoid: [Regime::TrendingUp]),
                failureCriteria: new FailureCriteria(maxDrawdownPct: 12, minWinRatePct: 40, minProfitFactor: 1.0, beatFd: true),
                capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, 100000),
                confidence: 7,
                predictedFailure: PredictedFailure::TrendDisappeared,
                expectations: new ThesisExpectations(winRatePct: 50, profitFactor: 1.5, monthlyTrades: 60, drawdownPct: 8),
            ));
            $this->line('• Locked Strategy Thesis recorded.');
        }

        $result = $service->run(
            $strategy->fresh(),
            CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30'),
            Granularity::M5, 100000, new CostModel,
        );
        $trades = $result?->summary->tradeCount ?? 0;

        $this->newLine();
        $this->info("Sequential demo #{$strategy->id} ready for {$user->email} — {$trades} backtest trades over NIFTY m5 (via the state-machine evaluator).");
        $this->line("Open: /admin/lab/strategies/{$strategy->id}  → Backtest / Thesis vs Reality.");
        if ($trades === 0) {
            $this->warn('No trades — the setup never completed on this data. Loosen the steps or widen the window.');
        }

        return self::SUCCESS;
    }
}
