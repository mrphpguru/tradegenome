<?php

namespace Tests\Feature\Domain\Insights;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Cards\BehavioralSignalContextCard;
use App\Domain\Insights\Cards\ExecutionVsHistoryCard;
use App\Domain\Insights\Cards\HoldDurationVsHistoryCard;
use App\Domain\Insights\Enums\CardKey;
use App\Domain\Insights\Services\InsightService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end test for the Execution Review insight surface.
 *
 * Drives a real fixture trader through real AnalyticsService → real
 * InsightService → asserts the typed cards come back with the right
 * shape, the right numbers, and the right observational phrasing.
 */
class ExecutionInsightServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Breakout',
        ]);
        $this->version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => CarbonImmutable::now()->subDays(120),
        ]);
    }

    public function test_forExecutionReview_returns_three_card_types_with_sufficient_baseline(): void
    {
        // Target: closed today, +200 pnl, 60-min hold, averaged_loser signal
        $target = $this->closedExecution(
            closedAt:  CarbonImmutable::now()->subHour(),
            openedAt:  CarbonImmutable::now()->subHours(2),
            pnl:       '200',
        );
        $this->attachSignal($target, BehavioralSignalType::AveragedLoser);

        // Baseline: 6 prior executions on same strategy + symbol within 90 days.
        // 3 with averaged_loser signal (losers), 3 without (winners).
        // Hold durations spread: 20, 25, 30, 30, 35, 40 → median = 30.
        $specs = [
            ['pnl' => '-100', 'hold' => 30, 'signal' => true],
            ['pnl' => '-50',  'hold' => 40, 'signal' => true],
            ['pnl' => '-75',  'hold' => 35, 'signal' => true],
            ['pnl' => '100',  'hold' => 20, 'signal' => false],
            ['pnl' => '50',   'hold' => 25, 'signal' => false],
            ['pnl' => '75',   'hold' => 30, 'signal' => false],
        ];
        $daysAgo = 5;
        foreach ($specs as $spec) {
            $closedAt = CarbonImmutable::now()->subDays($daysAgo);
            $openedAt = $closedAt->subMinutes($spec['hold']);
            $exec = $this->closedExecution(
                closedAt:  $closedAt,
                openedAt:  $openedAt,
                pnl:       $spec['pnl'],
            );
            if ($spec['signal']) {
                $this->attachSignal($exec, BehavioralSignalType::AveragedLoser);
            }
            $daysAgo++;
        }

        $cards = app(InsightService::class)->forExecutionReview($target->fresh(['strategyVersion', 'behavioralSignals']));

        $byKey = $this->indexByKey($cards);

        // --- Card 1: ExecutionVsHistoryCard ---
        $this->assertArrayHasKey(CardKey::ExecutionVsHistory->value, $byKey);
        /** @var ExecutionVsHistoryCard $exec */
        $exec = $byKey[CardKey::ExecutionVsHistory->value];
        $this->assertInstanceOf(ExecutionVsHistoryCard::class, $exec);
        $this->assertTrue($exec->sufficientSample, "expected sufficient sample; baseline n={$exec->baseline->sampleSize}");
        $this->assertSame(6, $exec->baseline->sampleSize);
        // Baseline expectancy = (-100-50-75+100+50+75)/6 = 0.00
        $this->assertSame('0.00', $exec->baselineExpectancy->value);
        // Observation reads naturally with trimmed-decimal trader-facing values
        $this->assertStringContainsString('P&L was +200', $exec->observation);
        $this->assertStringContainsString('same strategy & symbol, last 90 days', $exec->observation);
        $this->assertStringContainsString('n=6', $exec->observation);

        // --- Card 2: HoldDurationVsHistoryCard ---
        $this->assertArrayHasKey(CardKey::HoldDurationVsHistory->value, $byKey);
        /** @var HoldDurationVsHistoryCard $hold */
        $hold = $byKey[CardKey::HoldDurationVsHistory->value];
        $this->assertInstanceOf(HoldDurationVsHistoryCard::class, $hold);
        $this->assertTrue($hold->sufficientSample);
        // Median of [20, 25, 30, 30, 35, 40] = 30
        $this->assertSame('30.0', $hold->baselineMedianMinutes->value);
        // Target held 60 min
        $this->assertSame('60.0', $hold->thisMinutes->value);
        $this->assertStringContainsString('Held 60 min', $hold->observation);
        $this->assertStringContainsString('30-min median', $hold->observation);

        // --- Card 3: BehavioralSignalContextCard for averaged_loser ---
        $this->assertArrayHasKey(CardKey::BehavioralSignalContext->value, $byKey);
        /** @var BehavioralSignalContextCard $signal */
        $signal = $byKey[CardKey::BehavioralSignalContext->value];
        $this->assertInstanceOf(BehavioralSignalContextCard::class, $signal);
        $this->assertSame(BehavioralSignalType::AveragedLoser, $signal->signalType);
        $this->assertTrue($signal->sufficientSample, "expected sufficient sample; cohort sizes with={$signal->expectancyWith->sampleSize} without={$signal->expectancyWithout->sampleSize}");
        // With-signal expectancy: (-100-50-75)/3 = -75
        $this->assertSame('-75.00', $signal->expectancyWith->value);
        // Without-signal expectancy: (100+50+75)/3 = 75
        $this->assertSame('75.00', $signal->expectancyWithout->value);
        $this->assertStringContainsString('averaged loser', $signal->observation);
        $this->assertStringContainsString('-75', $signal->observation);
        $this->assertStringContainsString('+75', $signal->observation);
    }

    public function test_insufficient_baseline_yields_not_enough_data_observation(): void
    {
        // Target only — no baseline executions at all
        $target = $this->closedExecution(
            closedAt: CarbonImmutable::now()->subHour(),
            openedAt: CarbonImmutable::now()->subHours(2),
            pnl:      '100',
        );

        $cards = app(InsightService::class)->forExecutionReview($target->fresh(['strategyVersion', 'behavioralSignals']));

        $byKey = $this->indexByKey($cards);

        // ExecutionVsHistory + HoldDuration should still appear (with insufficient flag set)
        $exec = $byKey[CardKey::ExecutionVsHistory->value] ?? null;
        $hold = $byKey[CardKey::HoldDurationVsHistory->value] ?? null;

        $this->assertNotNull($exec);
        $this->assertNotNull($hold);
        $this->assertFalse($exec->sufficientSample);
        $this->assertFalse($hold->sufficientSample);
        $this->assertStringContainsString('Not enough data yet', $exec->observation);
        $this->assertStringContainsString('Not enough data yet', $hold->observation);
        $this->assertStringContainsString('baseline n=0', $exec->observation);

        // No signal on the target → no behavioral-signal cards at all
        $this->assertArrayNotHasKey(CardKey::BehavioralSignalContext->value, $byKey);
    }

    public function test_card_observations_are_descriptive_not_causal(): void
    {
        $target = $this->closedExecution(
            closedAt: CarbonImmutable::now()->subHour(),
            openedAt: CarbonImmutable::now()->subHours(2),
            pnl:      '100',
        );
        $this->attachSignal($target, BehavioralSignalType::OversizedPosition);

        // Add a small baseline so signal correlation has data
        for ($i = 0; $i < 4; $i++) {
            $other = $this->closedExecution(
                closedAt: CarbonImmutable::now()->subDays(5 + $i),
                openedAt: CarbonImmutable::now()->subDays(5 + $i)->subMinutes(20),
                pnl:      '50',
            );
            if ($i < 2) {
                $this->attachSignal($other, BehavioralSignalType::OversizedPosition);
            }
        }

        $cards = app(InsightService::class)->forExecutionReview($target->fresh(['strategyVersion', 'behavioralSignals']));

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'bad', 'good', 'should', 'avoid', 'always', 'never',
            'aggressive', 'reckless', 'disciplined', 'distracted',
            'emotional decision', 'overtraded', 'undisciplined',
        ];
        foreach ($cards as $card) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $card->observation,
                    "Card {$card->key->value} observation must stay descriptive — '{$word}' is interpretive/causal language."
                );
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $card->title,
                    "Card {$card->key->value} title must stay descriptive — '{$word}' is interpretive/causal language."
                );
            }
        }
    }

    public function test_baseline_period_ends_at_target_closed_at_so_self_is_excluded(): void
    {
        // Target closed at a known instant
        $targetClosedAt = CarbonImmutable::parse('2026-05-15 14:00:00');
        $target = $this->closedExecution(
            closedAt: $targetClosedAt,
            openedAt: $targetClosedAt->subHour(),
            pnl:      '200',
        );

        $cards = app(InsightService::class)->forExecutionReview($target->fresh(['strategyVersion', 'behavioralSignals']));

        $exec = collect($cards)->firstWhere('key', CardKey::ExecutionVsHistory);
        $this->assertNotNull($exec);
        // The baseline period's `end` must equal the target's closed_at — that's how
        // we exclude the target itself from the baseline cohort.
        $this->assertSame(
            $targetClosedAt->getTimestamp(),
            $exec->baseline->period->end->getTimestamp(),
            'baseline period must end at the target execution\'s closed_at',
        );
    }

    /** Helpers ----------------------------------------------- */

    /**
     * @param  list<\App\Domain\Insights\Cards\InsightCard>  $cards
     * @return array<string, \App\Domain\Insights\Cards\InsightCard>
     */
    private function indexByKey(array $cards): array
    {
        $out = [];
        foreach ($cards as $card) {
            $out[$card->key->value] = $card;
        }

        return $out;
    }

    private function closedExecution(
        CarbonImmutable $closedAt,
        CarbonImmutable $openedAt,
        string $pnl,
    ): StrategyExecution {
        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => bccomp($pnl, '0', 8) >= 0 ? '1.0' : '-1.0',
            'planned_at'          => $openedAt->subMinutes(15),
            'opened_at'           => $openedAt,
            'closed_at'           => $closedAt,
        ]);
    }

    private function attachSignal(StrategyExecution $exec, BehavioralSignalType $type): BehavioralSignal
    {
        return BehavioralSignal::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'type'                  => $type->value,
            'tier'                  => BehavioralSignalTier::Mechanical->value,
            'category'              => BehavioralSignalCategory::PositionManagement->value,
            'source'                => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'        => BehavioralSignalDetectionMode::Automatic->value,
            'status'                => BehavioralSignalStatus::Detected->value,
            'confidence'            => '0.90',
            'severity'              => BehavioralSignalSeverity::High->value,
            'evidence'              => [],
            'detected_at'           => $exec->closed_at,
        ]);
    }
}
