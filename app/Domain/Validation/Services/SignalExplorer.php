<?php

namespace App\Domain\Validation\Services;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Validation\DTOs\SignalReport;
use App\Domain\Validation\Indicators\IndicatorEngine;
use App\Domain\Validation\Strategy\ConditionEvaluator;
use App\Domain\Validation\Strategy\RulesetParser;
use Carbon\CarbonImmutable;

/**
 * Evaluates a strategy's ENTRY conditions over a candle window and reports the signal stream
 * (Validation context, Phase A2). A "signal" is a fresh entry trigger — the bar where the
 * entry condition becomes true after being false (an edge), not every bar it holds. Pure (no
 * I/O): the command reads candles via DatasetGateway and passes them in. No trades / no PnL.
 */
final class SignalExplorer
{
    public function __construct(
        private readonly RulesetParser $parser,
        private readonly IndicatorEngine $engine,
        private readonly ConditionEvaluator $evaluator,
    ) {}

    /**
     * @param  array<string, mixed>  $ruleset
     * @param  Bar[]  $bars
     */
    public function explore(
        string $strategy,
        string $instrument,
        array $ruleset,
        array $bars,
        CarbonImmutable $from,
        CarbonImmutable $to,
        string $granularity,
    ): SignalReport {
        $entry = $this->parser->entry($ruleset);

        $series = [
            'open' => $this->engine->input('open', $bars),
            'high' => $this->engine->input('high', $bars),
            'low' => $this->engine->input('low', $bars),
            'close' => $this->engine->input('close', $bars),
            'volume' => $this->engine->input('volume', $bars),
            'time' => array_map(fn ($b) => $b->ts->hour * 100 + $b->ts->minute, $bars),
        ];
        foreach ($this->parser->indicators($ruleset) as $spec) {
            $series[$spec->name] = $this->engine->compute($spec, $bars);
        }

        $signals = [];
        $previouslyTrue = false;
        foreach ($bars as $i => $bar) {
            $true = $this->evaluator->evaluate($entry, $series, $i);
            if ($true && ! $previouslyTrue) {
                $signals[] = $bar->ts; // fresh entry trigger
            }
            $previouslyTrue = $true;
        }

        $count = count($signals);
        $months = max(1.0, $from->diffInDays($to) / 30.4375);

        return new SignalReport(
            strategy: $strategy,
            instrument: $instrument,
            from: $from,
            to: $to,
            granularity: $granularity,
            barsScanned: count($bars),
            signalCount: $count,
            signalsPerMonth: round($count / $months, 1),
            firstSignal: $signals[0] ?? null,
            lastSignal: $count > 0 ? $signals[$count - 1] : null,
            signalTimestamps: $signals,
        );
    }
}
