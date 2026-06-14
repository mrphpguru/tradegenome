<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\DTOs\EvaluationReport;
use App\Domain\Validation\DTOs\OpenPosition;
use App\Domain\Validation\DTOs\TradeEvent;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Strategy\BarrierSpec;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\ExitSpec;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;

/**
 * Converts a strategy's entry + exit rules into a stream of completed trades over a candle
 * window (Validation context, Mode A). Pure (no I/O): the command reads candles via
 * DatasetGateway and passes them in.
 *
 * Model: one position at a time (no pyramiding). A fresh entry edge (false→true) opens a
 * position at the signal bar's close; while open, entry edges are ignored. Exits are checked
 * each subsequent bar in a fixed precedence — stop → target → signal → time — so a single bar
 * resolves deterministically; when a stop and target could both be touched intrabar the stop
 * is assumed first (conservative). Stop/target close at the barrier price; signal/time close
 * at the bar close. NO PnL is computed — this phase emits trade events only.
 */
final class StrategyEvaluator
{
    public function __construct(
        private readonly RulesetParser $parser,
        private readonly IndicatorEngine $engine,
        private readonly ConditionEvaluator $evaluator,
    ) {}

    /**
     * @param  array<string, mixed>  $ruleset
     * @param  Bar[]  $bars  ascending by timestamp
     */
    public function evaluate(
        string $strategy,
        string $instrument,
        array $ruleset,
        array $bars,
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $granularity,
    ): EvaluationReport {
        $entry = $this->parser->entry($ruleset);
        $exit = $this->parser->exits($ruleset);
        $direction = $this->parser->direction($ruleset);

        $series = [
            'open' => $this->engine->input('open', $bars),
            'high' => $this->engine->input('high', $bars),
            'low' => $this->engine->input('low', $bars),
            'close' => $this->engine->input('close', $bars),
            'volume' => $this->engine->input('volume', $bars),
            'time' => $this->timeSeries($bars),
        ];
        foreach ($this->parser->indicators($ruleset) as $spec) {
            $series[$spec->name] = $this->engine->compute($spec, $bars);
        }

        /** @var TradeEvent[] $trades */
        $trades = [];
        $entryCount = 0;
        $open = null;            // ['index' => int, 'at' => CarbonImmutable, 'price' => float]
        $prevEntryTrue = false;

        foreach ($bars as $i => $bar) {
            if ($open === null) {
                $entryTrue = $this->evaluator->evaluate($entry, $series, $i);
                if ($entryTrue && ! $prevEntryTrue) {
                    $open = ['index' => $i, 'at' => $bar->ts, 'price' => $bar->close];
                    $entryCount++;
                }
                $prevEntryTrue = $entryTrue;

                continue;
            }

            $hit = $this->resolveExit($open, $bar, $series, $i, $exit, $direction);
            if ($hit !== null) {
                [$exitPrice, $reason] = $hit;
                $trades[] = new TradeEvent(
                    direction: $direction,
                    entryAt: $open['at'],
                    entryPrice: $open['price'],
                    exitAt: $bar->ts,
                    exitPrice: $exitPrice,
                    barsHeld: $i - $open['index'],
                    exitReason: $reason,
                );
                $open = null;
                // Require a fresh edge before re-entering: seed prevEntryTrue with this bar's truth.
                $prevEntryTrue = $this->evaluator->evaluate($entry, $series, $i);
            }
        }

        $holdings = array_map(fn (TradeEvent $t) => $t->barsHeld, $trades);

        $openPosition = $open === null ? null : new OpenPosition(
            direction: $direction,
            entryAt: $open['at'],
            entryPrice: $open['price'],
            barsHeld: (count($bars) - 1) - $open['index'],
        );

        return new EvaluationReport(
            strategy: $strategy,
            instrument: $instrument,
            from: $from,
            to: $to,
            granularity: $granularity,
            barsScanned: count($bars),
            entryCount: $entryCount,
            exitCount: count($trades),
            avgHoldingBars: $holdings === [] ? 0.0 : round(array_sum($holdings) / count($holdings), 1),
            minHoldingBars: $holdings === [] ? 0 : min($holdings),
            maxHoldingBars: $holdings === [] ? 0 : max($holdings),
            trades: $trades,
            openPosition: $openPosition,
        );
    }

    /**
     * @param  array{index:int,at:CarbonImmutable,price:float}  $open
     * @param  array<string, array<int, float|null>>  $series
     * @return array{0: float, 1: ExitKind}|null  [exit price, reason] or null if no exit on this bar
     */
    /**
     * Clock time of each bar as HHMM (09:30 → 930, 15:15 → 1515) — lets a rule gate on the
     * session clock: `time >= 930` (no entries before 9:30) or a hard square-off exit
     * `time >= 1515`. Candle timestamps are market-local.
     *
     * @param  Bar[]  $bars
     * @return int[]
     */
    private function timeSeries(array $bars): array
    {
        return array_map(fn (Bar $b) => $b->ts->hour * 100 + $b->ts->minute, $bars);
    }

    private function resolveExit(array $open, Bar $bar, array $series, int $index, ExitSpec $exit, Direction $direction): ?array
    {
        $long = $direction === Direction::Bull;

        if ($exit->stop !== null) {
            $dist = $this->barrierDistance($exit->stop, $open, $series, $index);
            if ($dist !== null) {
                $level = $long ? $open['price'] - $dist : $open['price'] + $dist;
                if ($long ? $bar->low <= $level : $bar->high >= $level) {
                    return [$level, ExitKind::Stop];
                }
            }
        }

        if ($exit->target !== null) {
            $dist = $this->barrierDistance($exit->target, $open, $series, $index);
            if ($dist !== null) {
                $level = $long ? $open['price'] + $dist : $open['price'] - $dist;
                if ($long ? $bar->high >= $level : $bar->low <= $level) {
                    return [$level, ExitKind::Target];
                }
            }
        }

        if ($exit->signal !== null && $this->evaluator->evaluate($exit->signal, $series, $index)) {
            return [$bar->close, ExitKind::Signal];
        }

        if ($exit->timeBars !== null && ($index - $open['index']) >= $exit->timeBars) {
            return [$bar->close, ExitKind::Time];
        }

        return null;
    }

    /**
     * @param  array{index:int,at:CarbonImmutable,price:float}  $open
     * @param  array<string, array<int, float|null>>  $series
     */
    private function barrierDistance(BarrierSpec $barrier, array $open, array $series, int $index): ?float
    {
        $atrValue = $barrier->atrRef !== null ? ($series[$barrier->atrRef][$open['index']] ?? null) : null;

        return $barrier->distance($open['price'], $atrValue);
    }
}
