<?php

namespace App\Domain\MarketData\Structure\Strategy\Live;

use App\Domain\MarketData\CrossEngine\CrossEngineConditionRouter;
use App\Domain\MarketData\CrossEngine\OptionScope;
use App\Domain\MarketData\OptionStructure\Models\OptionStructureFact;
use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use App\Domain\MarketData\Structure\Strategy\Schema\FamilyConditionSchemaRegistry;
use App\Domain\MarketData\Structure\Strategy\StructureStrategy;
use Carbon\CarbonImmutable;

/**
 * "Is my strategy valid right now?" — evaluates a saved strategy's ENTRY conditions against the latest
 * available facts and reports which hold, with evidence (Strategy Evaluation surface, complementary to
 * the descriptive Coach). This is NOT a market call: it evaluates the trader's OWN predefined rules.
 *
 * Reuses the exact CrossEngineConditionRouter + BarNormalizer path the backtester/forward driver use, so
 * a "live" check and a backtest at the same bar give the identical per-condition answer (no divergence).
 * Tri-state per condition: met / not-met / no-data (so a missing feed never masquerades as "not met").
 */
final class LiveStrategyEvaluator
{
    public function __construct(
        private readonly CrossEngineConditionRouter $router,
        private readonly BarNormalizer $bars,
        private readonly FamilyConditionSchemaRegistry $schemas,
    ) {}

    public function evaluate(StructureStrategy $spec, string $symbol, string $timeframe): LiveEvaluation
    {
        $bars = $this->bars->loadRecent($symbol, $timeframe, 500);
        $priceHasData = $bars !== [];
        $lastBar = $priceHasData ? end($bars) : ['index' => 0, 'high' => 0.0, 'low' => 0.0, 'close' => 0.0];
        $i = (int) ($lastBar['index'] ?? 0);
        $barTime = isset($lastBar['ts']) ? CarbonImmutable::parse($lastBar['ts']) : CarbonImmutable::now();

        $scope = $spec->optionScope !== null
            ? new OptionScope($spec->optionScope['underlying'], $spec->optionScope['series'] ?? null, $spec->optionScope['cadence'])
            : null;
        $optionHasData = $scope !== null
            && OptionStructureFact::query()->where('underlying', strtoupper($scope->underlying))->exists();

        $conditions = [];
        foreach ($spec->enabledEntry() as $cond) {
            $engine = $cond['engine'] ?? 'price';

            // Price conditions with no bars loaded are "can't check yet", not "not met" — don't ask the
            // evaluator (an empty store would read as unmet). Option no-data is signalled by explain().
            if ($engine !== 'option' && ! $priceHasData) {
                $conditions[] = new ConditionResult($this->label($cond), $engine, 'nodata', 'No recent price structure to check');

                continue;
            }

            $ev = $this->router->explain($cond, $symbol, $timeframe, $i, $lastBar, $barTime, $scope);
            $conditions[] = new ConditionResult($this->label($cond), $engine, $ev->status, $ev->detail, $ev->distance);
        }

        return new LiveEvaluation(
            direction: $spec->direction,
            logic: $spec->logic,
            conditions: $conditions,
            priceHasData: $priceHasData,
            optionHasData: $optionHasData || $scope === null,
            asOf: $priceHasData ? $barTime->toDateTimeString() : '—',
            asOfTime: $priceHasData ? $barTime : null,
        );
    }

    /** @param array<string,mixed> $cond */
    private function label(array $cond): string
    {
        $base = $this->schemas->labelFor($cond['type'] ?? '') ?? ($cond['type'] ?? 'condition');
        $suffix = collect(['dir' => $cond['dir'] ?? null, 'archetype' => $cond['archetype'] ?? null, 'moved' => $cond['moved'] ?? null, 'direction' => $cond['direction'] ?? null, 'value' => $cond['value'] ?? null])
            ->filter(fn ($v) => $v !== null)->values()->implode(' · ');

        return $suffix === '' ? $base : "{$base} ({$suffix})";
    }
}
