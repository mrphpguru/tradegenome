<?php

namespace App\Domain\Validation\Process;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\DTOs\EvaluationReport;
use App\Domain\Validation\DTOs\OpenPosition;
use App\Domain\Validation\DTOs\TradeEvent;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\Enums\StepKind;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\ConditionGroup;
use App\Domain\Validation\Strategy\IndicatorSpec;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;

/**
 * Runs a sequential StrategyProcess — the Phase-2 state-machine evaluator (Strategy Builder §6).
 * Walks the bars through the ordered setup steps (WaitFor → Mark → EnterWhen), advancing one step
 * per qualifying bar, with optional reset (invalidation) and timeout. A Mark step captures the
 * current bar as a NAMED ANCHOR; later conditions and the risk plan reference it as «name».field
 * (and «entry» / «previous» are captured automatically at the entry bar). On entry it manages the
 * position with a structural stop (an anchor's high/low), an R-multiple target, or the classic
 * pct/atr/points/signal/time exits — emitting the same TradeEvent[] as StrategyEvaluator, so the
 * whole backtest/verdict pipeline downstream is unchanged.
 *
 * Sibling to StrategyEvaluator: systematic (1-trigger) strategies compile to a flat ruleset and use
 * that; multi-step processes use this. Pure + deterministic.
 */
final class SequenceEvaluator
{
    public function __construct(
        private readonly RulesetParser $parser,
        private readonly IndicatorEngine $engine,
        private readonly ConditionEvaluator $evaluator,
    ) {}

    /** @param Bar[] $bars ascending by timestamp */
    public function evaluate(StrategyProcess $process, array $bars, CarbonImmutable $from, CarbonImmutable $to): EvaluationReport
    {
        $n = count($bars);
        $series = $this->baseSeries($bars);
        foreach ($process->indicators as $spec) {
            $s = new IndicatorSpec((string) $spec['name'], strtolower((string) $spec['fn']), strtolower((string) ($spec['input'] ?? 'close')), isset($spec['period']) ? (int) $spec['period'] : null);
            $series[$s->name] = $this->engine->compute($s, $bars);
        }

        // Split the process: the ordered pre-entry steps (the setup) + the single exit step.
        $pre = [];
        $exitStep = null;
        foreach ($process->steps as $step) {
            if ($step->kind === StepKind::Exit) {
                $exitStep = $step;
            } else {
                $pre[] = [
                    'kind' => $step->kind,
                    'cond' => $step->condition !== null ? $this->parse($this->expandGlossary($step->condition, $process->glossary)) : null,
                    'anchor' => $step->anchor,
                ];
            }
        }
        $reset = $process->reset !== null ? $this->parse($this->expandGlossary($process->reset, $process->glossary)) : null;
        $exitSignal = $exitStep?->condition !== null ? $this->parse($exitStep->condition) : null;
        $risk = $exitStep->risk ?? [];
        $short = $process->direction === Direction::Bear;

        /** @var TradeEvent[] $trades */
        $trades = [];
        $entryCount = 0;
        $p = 0;                 // pointer into $pre
        $start = null;          // bar index the setup began (for timeout)
        $anchors = [];          // name → bar index
        $open = null;           // ['index','at','price']

        for ($i = 0; $i < $n; $i++) {
            $bar = $bars[$i];

            if ($open !== null) {
                $hit = $this->resolveExit($open, $bar, $series, $i, $risk, $exitSignal, $anchors, $short);
                if ($hit !== null) {
                    [$price, $reason] = $hit;
                    $trades[] = new TradeEvent($process->direction, $open['at'], $open['price'], $bar->ts, $price, $i - $open['index'], $reason);
                    $open = null;
                    [$p, $start, $anchors] = [0, null, []];
                }

                continue;
            }

            if ($p >= count($pre)) {
                continue;
            }

            $step = $pre[$p];
            $guard = $step['cond'] === null ? true : $this->evaluator->evaluate($step['cond'], $series, $i);

            // The entry trigger has priority over invalidation on its own bar: if EnterWhen fires
            // this bar we take the trade, and neither reset nor timeout may pre-empt it. Without
            // this, an invalidation that overlaps the entry geometry — e.g. "reset if price touches
            // EMA5" for a rejection short, where the entry candle's low has by definition crossed
            // back through EMA5 — would cancel every entry. Reset/timeout still tear down the setup
            // on any non-triggering bar, including while parked on EnterWhen awaiting the trigger.
            $entering = $guard && $step['kind'] === StepKind::EnterWhen;
            if (! $entering) {
                $invalidated = $reset !== null && $this->evaluator->evaluate($reset, $series, $i);
                $timedOut = $process->timeoutBars !== null && $start !== null && ($i - $start) > $process->timeoutBars;
                if ($invalidated || $timedOut) {
                    [$p, $start, $anchors] = [0, null, []];

                    continue;
                }
            }

            if (! $guard) {
                continue;
            }

            $start ??= $i;
            if ($step['kind'] === StepKind::Mark) {
                $this->captureAnchor($series, $anchors, $step['anchor'], $i, $n);
                $p++;
            } elseif ($step['kind'] === StepKind::EnterWhen) {
                $this->captureAnchor($series, $anchors, 'entry', $i, $n);
                if ($i > 0) {
                    $this->captureAnchor($series, $anchors, 'previous', $i - 1, $n);
                }
                $open = ['index' => $i, 'at' => $bar->ts, 'price' => $bar->close];
                $entryCount++;
            } else { // WaitFor
                $p++;
            }
        }

        $holdings = array_map(fn (TradeEvent $t) => $t->barsHeld, $trades);
        $openPosition = $open === null ? null : new OpenPosition($process->direction, $open['at'], $open['price'], ($n - 1) - $open['index']);

        return new EvaluationReport(
            strategy: 'process', instrument: $process->instrument, from: $from, to: $to,
            granularity: $process->timeframe, barsScanned: $n, entryCount: $entryCount, exitCount: count($trades),
            avgHoldingBars: $holdings === [] ? 0.0 : round(array_sum($holdings) / count($holdings), 1),
            minHoldingBars: $holdings === [] ? 0 : min($holdings),
            maxHoldingBars: $holdings === [] ? 0 : max($holdings),
            trades: $trades, openPosition: $openPosition,
        );
    }

    /** @return array<string,array<int,float|null>> */
    private function baseSeries(array $bars): array
    {
        $series = [
            'open' => $this->engine->input('open', $bars),
            'high' => $this->engine->input('high', $bars),
            'low' => $this->engine->input('low', $bars),
            'close' => $this->engine->input('close', $bars),
            'volume' => $this->engine->input('volume', $bars),
            'time' => array_map(fn (Bar $b) => $b->ts->hour * 100 + $b->ts->minute, $bars),
        ];

        // Candle-geometry primitives — the vocabulary the Glossary ("rejection candle" etc.) is
        // built on (STRATEGY_BUILDER.md §4, §7.2). Derived per bar from OHLC so a wick/body term
        // compiles to ordinary comparisons the ConditionEvaluator already understands.
        $series['body'] = array_map(fn (Bar $b) => abs($b->close - $b->open), $bars);
        $series['range'] = array_map(fn (Bar $b) => $b->high - $b->low, $bars);
        $series['upper_wick'] = array_map(fn (Bar $b) => $b->high - max($b->open, $b->close), $bars);
        $series['lower_wick'] = array_map(fn (Bar $b) => min($b->open, $b->close) - $b->low, $bars);

        // Range-relative proportions in [0,1] (upper_wick + body + lower_wick = range). These are
        // what the Glossary sliders address — "upper wick ≥ 60% of the candle" → upper_wick_pct ≥ 0.6
        // — since the evaluator compares operands and constants but can't multiply two operands.
        // A zero-range bar (totally flat) yields null → no match, which is the correct degenerate case.
        $series['upper_wick_pct'] = array_map(fn (Bar $b) => ($r = $b->high - $b->low) > 0 ? ($b->high - max($b->open, $b->close)) / $r : null, $bars);
        $series['lower_wick_pct'] = array_map(fn (Bar $b) => ($r = $b->high - $b->low) > 0 ? (min($b->open, $b->close) - $b->low) / $r : null, $bars);
        $series['body_pct'] = array_map(fn (Bar $b) => ($r = $b->high - $b->low) > 0 ? abs($b->close - $b->open) / $r : null, $bars);

        return $series;
    }

    private function parse(array $condition): ConditionGroup
    {
        return $this->parser->entry(['entry' => $condition]);
    }

    /**
     * Expand any {term:name} reference into its Glossary definition (recursively, with a cycle
     * guard), so a step's condition tree of defined terms lowers to plain comparisons over the
     * candle-geometry primitives the ConditionEvaluator already understands. An unknown term
     * lowers to an empty ANY group (never true) so a typo can't silently fire a trade.
     *
     * @param  array<string,mixed>  $condition
     * @param  array<string,array<string,mixed>>  $glossary
     * @return array<string,mixed>
     */
    private function expandGlossary(array $condition, array $glossary, int $depth = 0): array
    {
        if (isset($condition['term'])) {
            $def = $glossary[(string) $condition['term']] ?? null;

            return ($def === null || $depth > 10) ? ['any' => []] : $this->expandGlossary($def, $glossary, $depth + 1);
        }

        foreach (['all', 'any'] as $mode) {
            if (isset($condition[$mode]) && is_array($condition[$mode])) {
                $condition[$mode] = array_map(
                    fn ($child) => is_array($child) ? $this->expandGlossary($child, $glossary, $depth) : $child,
                    $condition[$mode],
                );
            }
        }

        return $condition;
    }

    /**
     * Capture a bar as a named anchor — exposed to conditions/risk as constant series «name».field
     * (open/high/low/close), resolvable at any index by the existing ConditionEvaluator.
     *
     * @param  array<string,array<int,float|null>>  $series
     * @param  array<string,int>  $anchors
     */
    private function captureAnchor(array &$series, array &$anchors, string $name, int $index, int $n): void
    {
        $anchors[$name] = $index;
        foreach (['open', 'high', 'low', 'close'] as $field) {
            $series["{$name}.{$field}"] = array_fill(0, $n, $series[$field][$index] ?? null);
        }
    }

    /**
     * @param  array{index:int,at:CarbonImmutable,price:float}  $open
     * @param  array<string,array<int,float|null>>  $series
     * @param  array<string,mixed>  $risk
     * @param  array<string,int>  $anchors
     * @return array{0:float,1:ExitKind}|null
     */
    private function resolveExit(array $open, Bar $bar, array $series, int $index, array $risk, ?ConditionGroup $signal, array $anchors, bool $short): ?array
    {
        $entry = $open['price'];
        $stopLevel = isset($risk['stop']) ? $this->level($risk['stop'], $entry, $series, $anchors, $open['index'], isStop: true, short: $short) : null;

        if ($stopLevel !== null && ($short ? $bar->high >= $stopLevel : $bar->low <= $stopLevel)) {
            return [$stopLevel, ExitKind::Stop];
        }

        if (isset($risk['target'])) {
            $targetLevel = $this->level($risk['target'], $entry, $series, $anchors, $open['index'], isStop: false, short: $short, stopLevel: $stopLevel);
            if ($targetLevel !== null && ($short ? $bar->low <= $targetLevel : $bar->high >= $targetLevel)) {
                return [$targetLevel, ExitKind::Target];
            }
        }

        if ($signal !== null && $this->evaluator->evaluate($signal, $series, $index)) {
            return [$bar->close, ExitKind::Signal];
        }

        if (isset($risk['time']['bars']) && ($index - $open['index']) >= max(1, (int) $risk['time']['bars'])) {
            return [$bar->close, ExitKind::Time];
        }

        return null;
    }

    /**
     * Resolve a stop/target barrier to an absolute price.
     *
     * @param  array<string,mixed>  $spec
     * @param  array<string,array<int,float|null>>  $series
     * @param  array<string,int>  $anchors
     */
    private function level(array $spec, float $entry, array $series, array $anchors, int $entryIndex, bool $isStop, bool $short, ?float $stopLevel = null): ?float
    {
        // Structural: an anchor's price (e.g. «previous».high).
        if (isset($spec['anchor'])) {
            $idx = $anchors[$spec['anchor']] ?? null;
            $field = (string) ($spec['field'] ?? 'close');

            return $idx === null ? null : ($series[$field][$idx] ?? null);
        }

        // R-multiple target: a multiple of the risk (entry → stop distance).
        if (! $isStop && isset($spec['r_multiple']) && $stopLevel !== null) {
            $risk = abs($entry - $stopLevel);

            return $short ? $entry - $spec['r_multiple'] * $risk : $entry + $spec['r_multiple'] * $risk;
        }

        // Distance barriers, resolved in the favourable/adverse direction.
        $dist = null;
        if (isset($spec['points'])) {
            $dist = (float) $spec['points'];
        } elseif (isset($spec['pct'])) {
            $dist = $entry * (float) $spec['pct'] / 100;
        } elseif (isset($spec['atr'])) {
            $atr = $series[(string) $spec['atr']][$entryIndex] ?? null;
            $dist = $atr === null ? null : $atr * (float) ($spec['mult'] ?? 1.0);
        }
        if ($dist === null) {
            return null;
        }

        // Stop is adverse (against the trade), target is favourable.
        $adverseUp = $short;            // for a short, adverse = price up
        $up = $isStop ? $adverseUp : ! $adverseUp;

        return $up ? $entry + $dist : $entry - $dist;
    }
}
