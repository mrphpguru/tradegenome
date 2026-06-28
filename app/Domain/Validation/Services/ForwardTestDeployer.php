<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Strategy\RulesetParser;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Deploys a strategy as a forward test (FT-1): freezes the ruleset + cost model, captures the
 * in-sample backtest as the baseline to compare forward performance against, and records the
 * deployment. From `deployed_at` onward the advancer tracks live candles.
 */
final class ForwardTestDeployer
{
    public function __construct(
        private readonly LabBacktestService $backtests,
        private readonly RulesetParser $parser,
    ) {}

    public function deploy(
        StrategyDefinition $strategy,
        User $user,
        float $startingCapital,
        CostModel $costs,
        ?CarbonImmutable $deployedAt = null,
    ): ForwardTest {
        $deployedAt ??= CarbonImmutable::now();
        $ruleset = $strategy->ruleset ?? [];
        $process = $strategy->process_json ?: null;   // Strategy-Builder strategies live here, not in ruleset
        $granularity = Granularity::tryFrom((string) $strategy->timeframe) ?? Granularity::M1;

        return ForwardTest::create([
            'user_id' => $user->id,
            'strategy_definition_id' => $strategy->id,
            'instrument' => strtoupper((string) ($strategy->instrument_scope[0] ?? '')),
            'granularity' => $granularity->value,
            'ruleset_snapshot' => $ruleset,
            'process_snapshot' => $process,
            'cost_model' => $this->costModelToArray($costs),
            'starting_capital' => $startingCapital,
            'baseline' => $this->baseline($strategy, $granularity, $startingCapital, $costs, $deployedAt),
            'warmup_bars' => $process !== null ? $this->processWarmupBars($process) : $this->warmupBars($ruleset),
            'status' => ForwardTestStatus::Active,
            'deployed_at' => $deployedAt,
            'last_evaluated_at' => null,
        ]);
    }

    /** The in-sample expectation: a backtest over the history BEFORE deployment. */
    private function baseline(StrategyDefinition $strategy, Granularity $g, float $capital, CostModel $costs, CarbonImmutable $deployedAt): array
    {
        $pre = $this->backtests->run($strategy, CarbonImmutable::parse('2015-01-01'), $deployedAt, $g, $capital, $costs);
        if ($pre === null) {
            return ['available' => false];
        }

        $s = $pre->summary;
        $outcomes = $pre->report->outcomes;
        $span = $outcomes === [] ? 1 : max(1, (int) $outcomes[0]->entryAt->diffInDays(end($outcomes)->exitAt));

        return [
            'available' => true,
            'winRatePct' => $s->winRatePct,
            'netReturnPct' => $s->netReturnPct,
            'expectancyPct' => $s->expectancyPct,
            'netMaxDrawdownPct' => $s->netMaxDrawdownPct,
            'tradeCount' => $s->tradeCount,
            'tradesPerDay' => round($s->tradeCount / $span, 2),
        ];
    }

    /** Longest indicator period — how many pre-deploy bars must prime the indicators. */
    private function warmupBars(array $ruleset): int
    {
        $max = 0;
        foreach ($this->parser->indicators($ruleset) as $spec) {
            $max = max($max, (int) ($spec->period ?? 0));
        }

        return $max;
    }

    /** Same, for a Process strategy — its indicators are spelled out in `process_json`. */
    private function processWarmupBars(array $process): int
    {
        $max = 0;
        foreach (($process['indicators'] ?? []) as $spec) {
            $max = max($max, (int) ($spec['period'] ?? 0));
        }

        return $max;
    }

    private function costModelToArray(CostModel $c): array
    {
        return [
            'brokeragePerOrder' => $c->brokeragePerOrder,
            'exchangeFeeBps' => $c->exchangeFeeBps,
            'sttBps' => $c->sttBps,
            'slippageBps' => $c->slippageBps,
        ];
    }
}
