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
use App\Domain\Validation\Services\LabBacktestService;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Seeds ONE complete, viewable Strategy Lab example for a given user: a user-owned NIFTY · m5
 * strategy (the granularity that actually has candles) with a LOCKED Strategy Thesis. Unlike
 * lab:seed-strategies (global examples, no thesis), this one populates the whole pipeline end to
 * end — Definition, Backtest (real numbers), Thesis vs Reality (graded verdict), Record to ledger.
 * Idempotent by (name, owner).
 */
class LabSeedVerdictDemoCommand extends Command
{
    protected $signature = 'lab:seed-verdict-demo {email : The owner the demo strategy belongs to}';

    protected $description = 'Seed one complete NIFTY·m5 strategy + locked thesis so the Verdict tab is fully populated.';

    public function handle(LabBacktestService $service): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $strategy = StrategyDefinition::updateOrCreate(
            ['name' => 'Demo · EMA Trend (NIFTY m5)', 'created_by' => $user->id],
            [
                'influencer_id' => null,
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Validated,
                'metadata_json' => [
                    'claim' => ['metric' => 'win_rate', 'min' => 70, 'max' => 85],
                    'thesis' => [
                        'summary' => 'Stay long while price holds above its 5/20/50 EMAs; step aside on two closes below the fast EMA.',
                        'best' => 'Sustained trending markets',
                        'worst' => 'Choppy, range-bound sessions',
                    ],
                ],
                'ruleset' => [
                    'indicators' => [
                        'ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5],
                        'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                        'ema50' => ['fn' => 'ema', 'input' => 'close', 'period' => 50],
                    ],
                    'entry' => ['all' => [
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema5'],
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema20'],
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema50'],
                    ]],
                    'exit' => ['any' => [
                        ['consecutive' => ['bars' => 2, 'condition' => ['op' => 'lt', 'left' => 'close', 'right' => 'ema5']]],
                    ]],
                ],
            ],
        );

        if ($strategy->thesis === null) {
            StrategyThesis::record($strategy, $user, new StrategyThesisData(
                intent: ThesisIntent::OwnIdea,
                edgeThesis: EdgeThesis::TrendPersistence,
                frequency: TradeFrequency::Intraday,
                holding: HoldingExpectation::Minutes,
                regime: new RegimeExpectation(works: [Regime::TrendingUp], avoid: [Regime::RangeBound]),
                failureCriteria: new FailureCriteria(maxDrawdownPct: 15, minWinRatePct: 45, minProfitFactor: 1.0, beatFd: true),
                capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, 100000),
                confidence: 8,
                predictedFailure: PredictedFailure::TrendDisappeared,
                expectations: new ThesisExpectations(winRatePct: 60, profitFactor: 1.4, monthlyTrades: 40, drawdownPct: 10),
            ));
            $this->line('• Locked Strategy Thesis recorded.');
        } else {
            $this->line('• Thesis already present (left untouched — it is immutable).');
        }

        // Verify the pipeline actually produces evidence over the available candles.
        $result = $service->run(
            $strategy->fresh(),
            CarbonImmutable::parse('2026-06-01'), CarbonImmutable::parse('2026-06-30'),
            Granularity::M5, 100000, new CostModel,
        );
        $trades = $result?->summary->tradeCount ?? 0;

        $this->newLine();
        $this->info("Demo strategy #{$strategy->id} ready for {$user->email} — {$trades} backtest trades over the NIFTY m5 candles.");
        $this->line("Open: /admin/lab/strategies/{$strategy->id}  → the “Thesis vs Reality” tab.");
        if ($trades === 0) {
            $this->warn('No trades produced — the Verdict tab will show “no evidence”. Check NIFTY m5 candle coverage.');
        }

        return self::SUCCESS;
    }
}
