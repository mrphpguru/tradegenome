<?php

namespace App\Domain\Validation\Inspector;

use App\Domain\Dataset\DatasetGateway;
use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\DatasetQuery;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\DatasetKind;
use App\Domain\Dataset\Enums\DataSource;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Enums\ExitKind;
use App\Domain\Validation\Strategy\Comparison;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\ConditionGroup;
use App\Domain\Validation\Strategy\ConsecutiveCondition;
use App\Domain\Validation\Strategy\IndicatorSpec;
use App\Domain\Validation\Strategy\RulesetParser;
use App\Domain\Validation\Indicators\IndicatorEngine;

/**
 * Turns a normalised InspectableTrade into the render-ready TradeInspectorView (TI-1). Source-
 * agnostic: it only needs the candle path (loaded here via the SSOT gateway) plus the strategy's
 * own indicators and rules. Pure derive-on-read — nothing is persisted. The assessment is
 * arithmetic + a small decision table (no AI); the post-exit panel reads candles past the exit so
 * the trader can see what they left on the table.
 */
final class TradeInspectorAssembler
{
    private const MCX_FUTURES = ['CRUDEOIL', 'NATURALGAS'];
    private const BEFORE = 50;
    private const AFTER = 50;
    private const W = 900;
    private const H = 320;

    /** Calendar-day padding per granularity so ≥50 bars exist on each side after slicing. */
    private const DAY_PAD = ['m1' => 3, 'm5' => 6, 'm15' => 12, 'h1' => 25, 'd1' => 120];

    /** Price-overlay colours assigned by period rank (fast → slow). */
    private const OVERLAY_COLORS = ['#f59e0b', '#3b82f6', '#8b5cf6', '#14b8a6', '#ec4899'];

    public function __construct(
        private readonly DatasetGateway $gateway,
        private readonly RulesetParser $parser,
        private readonly IndicatorEngine $engine,
        private readonly ConditionEvaluator $evaluator,
        private readonly \App\Domain\Dataset\Services\CandleResampler $resampler,
    ) {}

    public function assemble(InspectableTrade $t): ?TradeInspectorView
    {
        $bars = $this->loadCandles($t);
        if ($bars === []) {
            return null;
        }

        $idxByTs = [];
        foreach ($bars as $i => $b) {
            $idxByTs[$b->ts->getTimestamp()] = $i;
        }
        $entryIdx = $idxByTs[$t->entryAt->getTimestamp()] ?? null;
        $exitIdx = $idxByTs[$t->exitAt->getTimestamp()] ?? null;
        if ($entryIdx === null || $exitIdx === null) {
            return null;
        }

        $series = $this->buildSeries($bars, $t->ruleset);
        $specs = $this->parser->indicators($t->ruleset);

        $start = max(0, $entryIdx - self::BEFORE);
        $end = min(count($bars) - 1, $exitIdx + self::AFTER);

        return new TradeInspectorView(
            header: $this->header($t),
            chart: $this->chart($t, $bars, $series, $specs, $start, $end, $entryIdx, $exitIdx, $idxByTs),
            strategyState: $this->strategyState($t, $bars, $series, $specs, $entryIdx),
            metrics: $metrics = $this->metrics($t),
            assessment: $this->assessment($t, $bars, $entryIdx, $metrics),
            postExit: $this->postExit($t, $bars, $exitIdx),
            entryExplain: $this->explainEntry($t, $series, $entryIdx),
            exitExplain: $this->explainExit($t, $series, $exitIdx),
            adjustRulesEnabled: $t->strategyId !== null,
        );
    }

    /** @return Bar[] */
    private function loadCandles(InspectableTrade $t): array
    {
        $g = Granularity::tryFrom($t->granularity) ?? Granularity::M1;
        $pad = self::DAY_PAD[$t->granularity] ?? 5;
        $from = $t->entryAt->subDays($pad)->startOfDay();
        $to = $t->exitAt->addDays($pad)->endOfDay();

        $read = fn (Granularity $gran) => $this->gateway->read(new DatasetQuery(
            kind: DatasetKind::Candle,
            instrument: $t->instrument,
            window: new TimeWindow($from, $to, $gran),
            source: DataSource::SmartApiHistorical,
            contractExpiry: in_array($t->instrument, self::MCX_FUTURES, true) ? 'front' : '',
        ))->points;

        // Same 1-min-as-source-of-truth rule as the backtest/forward: resample the chart from the
        // 1-min base so the entry/exit bars line up with the trade on any timeframe.
        $minutes = $g->barLengthMinutes();
        if ($g === Granularity::M1 || $minutes === null) {
            return $read($g);
        }

        $base = $read(Granularity::M1);

        return $base !== [] ? $this->resampler->resample($base, $minutes) : $read($g);
    }

    /** @param Bar[] $bars @return array<string, array<int, float|null>> */
    private function buildSeries(array $bars, array $ruleset): array
    {
        $series = [
            'open' => $this->engine->input('open', $bars),
            'high' => $this->engine->input('high', $bars),
            'low' => $this->engine->input('low', $bars),
            'close' => $this->engine->input('close', $bars),
            'volume' => $this->engine->input('volume', $bars),
            'time' => array_map(fn (Bar $b) => $b->ts->hour * 100 + $b->ts->minute, $bars),
        ];
        foreach ($this->parser->indicators($ruleset) as $spec) {
            $series[$spec->name] = $this->engine->compute($spec, $bars);
        }

        return $series;
    }

    private function header(InspectableTrade $t): array
    {
        return [
            'strategyId' => $t->strategyId,
            'strategyName' => $t->strategyName,
            'instrument' => $t->instrument,
            'granularity' => $t->granularity,
            'direction' => $t->direction->label(),
            'sign' => $t->direction->sign(),
            'entryAt' => $t->entryAt->format('y-m-d H:i'),
            'entryPrice' => $t->entryPrice,
            'exitAt' => $t->exitAt->format('y-m-d H:i'),
            'exitPrice' => $t->exitPrice,
            'pnlPts' => round($t->direction->sign() * ($t->exitPrice - $t->entryPrice), 2),
            'durationBars' => $t->durationBars,
            'exitReason' => $t->exitReason->label(),
            'source' => $t->source,
        ];
    }

    /**
     * @param  Bar[]  $bars
     * @param  array<string, array<int, float|null>>  $series
     * @param  IndicatorSpec[]  $specs
     * @param  array<int,int>  $idxByTs
     */
    private function chart(InspectableTrade $t, array $bars, array $series, array $specs, int $start, int $end, int $entryIdx, int $exitIdx, array $idxByTs): array
    {
        $lo = INF;
        $hi = -INF;
        for ($i = $start; $i <= $end; $i++) {
            $lo = min($lo, $bars[$i]->low);
            $hi = max($hi, $bars[$i]->high);
        }
        $overlaySpecs = array_values(array_filter($specs, fn (IndicatorSpec $s) => in_array($s->fn, ['ema', 'sma', 'vwap'], true)));
        foreach ($overlaySpecs as $spec) {
            for ($i = $start; $i <= $end; $i++) {
                $v = $series[$spec->name][$i] ?? null;
                if ($v !== null) {
                    $lo = min($lo, $v);
                    $hi = max($hi, $v);
                }
            }
        }
        $pad = max(($hi - $lo) * 0.05, 0.01);
        $lo -= $pad;
        $hi += $pad;
        $count = max($end - $start + 1, 1);

        $x = fn (int $i) => round(($i - $start) / max($count - 1, 1) * self::W, 1);
        $y = fn (float $p) => round(self::H - ($p - $lo) / max($hi - $lo, 0.0001) * self::H, 1);

        $candles = [];
        for ($i = $start; $i <= $end; $i++) {
            $b = $bars[$i];
            $top = $y(max($b->open, $b->close));
            $bot = $y(min($b->open, $b->close));
            $candles[] = [
                'x' => $x($i),
                'bodyY' => $top,
                'bodyH' => max($bot - $top, 1.0),
                'wickHi' => $y($b->high),
                'wickLo' => $y($b->low),
                'up' => $b->close >= $b->open,
            ];
        }

        $overlays = [];
        foreach ($overlaySpecs as $rank => $spec) {
            $pts = [];
            for ($i = $start; $i <= $end; $i++) {
                $v = $series[$spec->name][$i] ?? null;
                if ($v !== null) {
                    $pts[] = $x($i).','.$y($v);
                }
            }
            $overlays[] = [
                'name' => strtoupper($spec->name),
                'color' => self::OVERLAY_COLORS[$rank % count(self::OVERLAY_COLORS)],
                'points' => implode(' ', $pts),
            ];
        }

        $markers = [['x' => $x($entryIdx), 'y' => $y($t->entryPrice), 'kind' => 'entry', 'label' => 'Entry']];
        foreach ($t->legs as $leg) {
            $li = $idxByTs[$leg->exitAt->getTimestamp()] ?? null;
            if ($li === null) {
                continue;
            }
            $isPartial = $leg->exitReason === ExitKind::Target && count($t->legs) > 1;
            $markers[] = [
                'x' => $x($li),
                'y' => $y($leg->exitPrice),
                'kind' => $isPartial ? 'partial' : 'final',
                'label' => $leg->quantity.' '.($isPartial ? '◎' : '▼'),
            ];
        }
        if ($t->legs === []) {
            $markers[] = ['x' => $x($exitIdx), 'y' => $y($t->exitPrice), 'kind' => 'final', 'label' => 'Exit'];
        }

        return [
            'w' => self::W, 'h' => self::H,
            'cw' => round(self::W / $count * 0.6, 1),
            'candles' => $candles,
            'overlays' => $overlays,
            'markers' => $markers,
            'entryX' => $x($entryIdx),
            'exitX' => $x($exitIdx),
        ];
    }

    /**
     * @param  Bar[]  $bars
     * @param  array<string, array<int, float|null>>  $series
     * @param  IndicatorSpec[]  $specs
     */
    private function strategyState(InspectableTrade $t, array $bars, array $series, array $specs, int $entryIdx): array
    {
        $rows = [];
        $trendable = [];   // [name => value] for ema/sma, in period order
        foreach ($specs as $spec) {
            $v = $series[$spec->name][$entryIdx] ?? null;
            $rows[] = ['name' => strtoupper($spec->name), 'value' => $v === null ? '—' : number_format($v, 2)];
            if (in_array($spec->fn, ['ema', 'sma'], true) && $v !== null) {
                $trendable[strtoupper($spec->name)] = ['period' => $spec->period ?? 0, 'value' => $v];
            }
        }

        $close = $bars[$entryIdx]->close;
        uasort($trendable, fn ($a, $b) => $a['period'] <=> $b['period']);

        $distance = null;
        if ($trendable !== []) {
            $fast = reset($trendable);
            $distance = ['name' => array_key_first($trendable), 'pts' => round($close - $fast['value'], 2)];
        }

        $structure = null;
        if (count($trendable) >= 2) {
            $parts = [];
            $names = array_keys($trendable);
            $vals = array_values($trendable);
            for ($i = 0; $i < count($names); $i++) {
                $parts[] = $names[$i];
                if ($i < count($names) - 1) {
                    $parts[] = $vals[$i]['value'] > $vals[$i + 1]['value'] ? '>' : ($vals[$i]['value'] < $vals[$i + 1]['value'] ? '<' : '=');
                }
            }
            $structure = implode(' ', $parts);
        }

        return [
            'rows' => $rows,
            'close' => number_format($close, 2),
            'distance' => $distance,
            'structure' => $structure,
        ];
    }

    private function metrics(InspectableTrade $t): array
    {
        $sign = $t->direction->sign();
        $mfePts = round($t->mfePct / 100 * $t->entryPrice, 2);
        $maePts = round(abs($t->maePct) / 100 * $t->entryPrice, 2);

        if ($t->legs !== []) {
            $total = array_sum(array_map(fn ($leg) => $leg->pnlPoints(), $t->legs));
            $realized = round($total / max($t->entryQuantity, 1), 2);
        } else {
            $realized = round($sign * ($t->exitPrice - $t->entryPrice), 2);
        }

        $capture = $mfePts > 0 ? (int) round($realized / $mfePts * 100) : 0;

        return [
            'mfePts' => $mfePts,
            'maePts' => $maePts,
            'realizedPts' => $realized,
            'capturePct' => $capture,
            'durationBars' => $t->durationBars,
        ];
    }

    /**
     * Evidence-based — facts and an objective review-area classification, never opinions like
     * "entry quality good". @param Bar[] $bars
     */
    private function assessment(InspectableTrade $t, array $bars, int $entryIdx, array $metrics): array
    {
        $sign = $t->direction->sign();
        $n = count($bars);

        $barsToFavor = null;
        for ($j = 1; $entryIdx + $j < $n && $j <= $t->durationBars; $j++) {
            if ($sign * ($bars[$entryIdx + $j]->close - $t->entryPrice) > 0) {
                $barsToFavor = $j;
                break;
            }
        }

        $lines = [];
        $lines[] = ['icon' => '•', 'text' => 'MAE '.number_format($metrics['maePts'], 1).' pts (max against the position)'];
        $lines[] = ['icon' => '•', 'text' => $barsToFavor !== null
            ? "Moved in favor within {$barsToFavor} bar".($barsToFavor === 1 ? '' : 's')
            : 'Never closed in favor while open'];
        if ($metrics['mfePts'] > 0) {
            $lines[] = ['icon' => '•', 'text' => "Captured {$metrics['capturePct']}% of the ".number_format($metrics['mfePts'], 1).' pt favorable move'];
        }

        $reviewArea = $this->reviewArea($t, $metrics);

        return ['lines' => $lines, 'reviewArea' => $reviewArea];
    }

    private function reviewArea(InspectableTrade $t, array $metrics): ?string
    {
        $realized = $metrics['realizedPts'];
        $mfe = $metrics['mfePts'];

        // Runner round-tripped: a partial booked profit but the runner came back negative.
        if (count($t->legs) > 1) {
            $partial = array_filter($t->legs, fn ($l) => $l->exitReason === ExitKind::Target);
            $runner = array_filter($t->legs, fn ($l) => $l->exitReason !== ExitKind::Target);
            $partialPts = array_sum(array_map(fn ($l) => $l->pnlPoints(), $partial));
            $runnerPts = array_sum(array_map(fn ($l) => $l->pnlPoints(), $runner));
            if ($partialPts > 0 && $runnerPts < 0) {
                return 'Position management (runner round-tripped)';
            }
        }

        return match (true) {
            $mfe <= 0 => 'Entry (never moved in favor)',
            $realized <= 0 && $mfe >= 2 * abs($realized) => 'Exit / target (was in profit, exited at a loss)',
            $realized <= 0 => 'Entry (small favorable move)',
            $metrics['capturePct'] < 50 => 'Exit logic (kept under half the available move)',
            default => null,
        };
    }

    /** @param Bar[] $bars */
    private function postExit(InspectableTrade $t, array $bars, int $exitIdx): array
    {
        $sign = $t->direction->sign();
        $n = count($bars);

        $rows = [];
        foreach ([5, 10, 20, 50] as $k) {
            $i = $exitIdx + $k;
            if ($i < $n) {
                $rows[] = ['label' => "+{$k} bars", 'pts' => round($sign * ($bars[$i]->close - $t->exitPrice), 1)];
            }
        }

        $maxMove = 0.0;
        for ($j = 1; $exitIdx + $j < $n && $j <= self::AFTER; $j++) {
            $fav = $sign > 0 ? $bars[$exitIdx + $j]->high : $bars[$exitIdx + $j]->low;
            $maxMove = max($maxMove, $sign * ($fav - $t->exitPrice));
        }

        return ['rows' => $rows, 'maxMovePts' => round($maxMove, 1)];
    }

    /** @param array<string, array<int, float|null>> $series */
    private function explainEntry(InspectableTrade $t, array $series, int $entryIdx): array
    {
        try {
            $group = $this->parser->entry($t->ruleset);
        } catch (\Throwable) {
            return [];
        }

        return $this->explainChildren($group, $series, $entryIdx);
    }

    /** @param array<string, array<int, float|null>> $series */
    private function explainExit(InspectableTrade $t, array $series, int $exitIdx): array
    {
        // Barrier exits (target/stop) and bar-count time exits have no signal tree to walk.
        if ($t->exitReason === ExitKind::Target) {
            return [['met' => true, 'text' => 'Profit target hit', 'detail' => null]];
        }
        if ($t->exitReason === ExitKind::Stop) {
            return [['met' => true, 'text' => 'Stop hit', 'detail' => null]];
        }

        $signal = $this->parser->exits($t->ruleset)->signal;
        if ($signal === null) {
            return [['met' => true, 'text' => $t->exitReason->label().' exit', 'detail' => null]];
        }

        return $this->explainChildren($signal, $series, $exitIdx);
    }

    /** @param array<string, array<int, float|null>> $series @return array<int,array{met:bool,text:string,detail:?string}> */
    private function explainChildren(ConditionGroup $group, array $series, int $index): array
    {
        $lines = [];
        foreach ($group->children as $child) {
            if ($child instanceof ConditionGroup) {
                $lines = array_merge($lines, $this->explainChildren($child, $series, $index));
            } else {
                $lines[] = $this->explainNode($child, $series, $index);
            }
        }

        return $lines;
    }

    /** @param array<string, array<int, float|null>> $series @return array{met:bool,text:string,detail:?string} */
    private function explainNode(Comparison|ConsecutiveCondition $node, array $series, int $index): array
    {
        $met = $this->evaluator->evaluate($node, $series, $index);

        if ($node instanceof ConsecutiveCondition) {
            $inner = $node->condition;
            $text = $inner instanceof Comparison
                ? "{$node->bars} bars in a row: ".$this->phrase($inner)
                : "{$node->bars} bars in a row (group)";

            return ['met' => $met, 'text' => $text, 'detail' => null];
        }

        // Session time gate → trader language, not "time ≥ 930".
        if ($node->left === 'time' && $node->rightValue !== null) {
            $clock = sprintf('%02d:%02d', intdiv((int) $node->rightValue, 100), (int) $node->rightValue % 100);
            $word = in_array($node->operator->value, ['lt', 'lte'], true) ? 'Before' : 'After';

            return ['met' => $met, 'text' => "{$word} {$clock}", 'detail' => null];
        }

        $left = $series[$node->left][$index] ?? null;
        $right = $node->rightRef !== null ? ($series[$node->rightRef][$index] ?? null) : $node->rightValue;
        $detail = ($left !== null && $right !== null)
            ? number_format($left, 2).' '.$node->operator->label().' '.number_format((float) $right, 2)
            : null;

        return ['met' => $met, 'text' => $this->phrase($node), 'detail' => $detail];
    }

    private function phrase(Comparison $c): string
    {
        $right = $c->rightRef !== null ? strtoupper($c->rightRef) : (string) $c->rightValue;

        return strtoupper($c->left).' '.$c->operator->label().' '.$right;
    }
}
