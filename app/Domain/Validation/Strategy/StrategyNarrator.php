<?php

namespace App\Domain\Validation\Strategy;

use App\Domain\Validation\DTOs\NarratedRuleset;
use App\Domain\Validation\Enums\Direction;
use Throwable;

/**
 * Renders a strategy ruleset into plain English (Validation context, Strategy Lab) for the
 * Definition tab — indicators, the entry conditions, and the exit rules — so a trader reads
 * what the strategy does, not DSL JSON. Pure; tolerant of malformed rulesets (returns what it
 * can). Mirrors only the engine's real vocabulary; invents no behaviour.
 */
final class StrategyNarrator
{
    public function __construct(private readonly RulesetParser $parser) {}

    public function narrate(array $ruleset): NarratedRuleset
    {
        return new NarratedRuleset(
            direction: $this->parser->direction($ruleset) === Direction::Bull ? 'Long (buys)' : 'Short (sells)',
            indicators: $this->indicators($ruleset),
            entryMode: $this->entryMode($ruleset),
            entryLines: $this->entryLines($ruleset),
            exitLines: $this->exitLines($ruleset),
        );
    }

    /** @return string[] */
    private function indicators(array $ruleset): array
    {
        return array_map(function (IndicatorSpec $s) {
            return match ($s->fn) {
                'ema', 'sma', 'rsi' => "{$s->name} = ".strtoupper($s->fn)."({$s->input}, {$s->period})",
                'atr' => "{$s->name} = ATR({$s->period})",
                'vwap' => "{$s->name} = VWAP (session-anchored)",
                default => "{$s->name} = {$s->fn}",
            };
        }, $this->parser->indicators($ruleset));
    }

    private function entryMode(array $ruleset): string
    {
        try {
            return strtoupper($this->parser->entry($ruleset)->mode);
        } catch (Throwable) {
            return 'ALL';
        }
    }

    /** @return string[] */
    private function entryLines(array $ruleset): array
    {
        try {
            $group = $this->parser->entry($ruleset);
        } catch (Throwable) {
            return [];
        }

        return array_map(fn ($child) => $this->node($child), $group->children);
    }

    /** @return string[] */
    private function exitLines(array $ruleset): array
    {
        try {
            $exit = $this->parser->exits($ruleset);
        } catch (Throwable) {
            return [];
        }

        if ($exit->isEmpty()) {
            return ['No exit rules — the position stays open'];
        }

        $lines = [];
        if ($exit->signal !== null) {
            $join = $exit->signal->mode === ConditionGroup::ANY ? ' or ' : ' and ';
            $parts = array_map(fn ($c) => $this->node($c), $exit->signal->children);
            $lines[] = 'Signal: '.implode($join, $parts);
        }
        if ($exit->stop !== null) {
            $lines[] = 'Stop: '.$this->barrier($exit->stop);
        }
        if ($exit->target !== null) {
            $lines[] = 'Target: '.$this->barrier($exit->target);
        }
        if ($exit->timeBars !== null) {
            $lines[] = "Time: exit after {$exit->timeBars} bars";
        }

        return $lines;
    }

    private function node(ConditionGroup|Comparison|ConsecutiveCondition $node): string
    {
        if ($node instanceof ConditionGroup) {
            $join = $node->mode === ConditionGroup::ANY ? ' or ' : ' and ';

            return '('.implode($join, array_map(fn ($c) => $this->node($c), $node->children)).')';
        }
        if ($node instanceof ConsecutiveCondition) {
            return "{$node->bars} consecutive bars where ".$this->node($node->condition);
        }

        $right = $node->rightRef ?? (string) $node->rightValue;

        return "{$node->left} {$node->operator->label()} {$right}";
    }

    private function barrier(BarrierSpec $b): string
    {
        if ($b->points !== null) {
            return rtrim(rtrim(number_format($b->points, 2), '0'), '.').' points';
        }
        if ($b->pct !== null) {
            return rtrim(rtrim(number_format($b->pct, 2), '0'), '.').'% from entry';
        }

        return rtrim(rtrim(number_format($b->atrMult, 2), '0'), '.')."× {$b->atrRef}";
    }
}
