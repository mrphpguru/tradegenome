<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\Enums\StepKind;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use App\Domain\Validation\Strategy\StrategyNarrator;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Strategy Lab — Detail Workspace shell (Strategy Lab step 2; docs/strategy-lab/STRATEGY_LAB_UX.md §5).
 * Hero + Definition tab (human-readable rules, coverage, expressibility); Backtest / Forward
 * Test / Compare are deep-linkable tabs but render placeholders until their steps ship.
 * Read-only, ownership-scoped; every cell backed by a real engine surface.
 */
class StrategyDetail extends Component
{
    public StrategyDefinition $strategy;

    #[Url]
    public string $tab = 'definition';

    public const TABS = ['definition', 'backtest', 'verdict', 'forward', 'compare'];

    public function mount(StrategyDefinition $strategy): void
    {
        // Single-tenant: only the owner or a global/system strategy is viewable.
        abort_unless($strategy->created_by === null || $strategy->created_by === auth()->id(), 403);

        $this->strategy = $strategy;
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'definition';
        }
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, self::TABS, true) ? $tab : 'definition';
    }

    public function render(
        StrategyNarrator $narrator,
        StrategyExpressibility $expressibility,
        StrategyCoverageProbe $coverage,
    ) {
        $ruleset = $this->strategy->ruleset ?? [];
        $instrument = strtoupper((string) ($this->strategy->instrument_scope[0] ?? ''));
        $granularity = Granularity::tryFrom((string) $this->strategy->timeframe) ?? Granularity::M1;

        $process = $this->strategy->process_json ? StrategyProcess::fromArray($this->strategy->process_json) : null;
        $isProcess = $process !== null;

        $expr = $expressibility->check($ruleset);
        $cov = $coverage->probe($instrument, $granularity);
        $narration = $narrator->narrate($ruleset);

        // A Process is inherently expressible — it backtests via the state-machine evaluator, so
        // the flat-ruleset narrator/expressibility don't apply to it.
        $exprOk = $isProcess ? true : $expr->ok;
        $hasRules = $isProcess ? true : count($narration->entryLines) > 0;
        $runnable = $exprOk && $cov !== null;
        $directionLabel = $isProcess
            ? ($process->direction === Direction::Bear ? 'Short' : 'Long')
            : $narration->direction;

        return view('livewire.lab.strategy-detail', [
            'instrument' => $instrument,
            'granularity' => $granularity->value,
            'narration' => $narration,
            'isProcess' => $isProcess,
            'directionLabel' => $directionLabel,
            'sequence' => $isProcess ? $this->sequenceLines($process) : [],
            'processIndicators' => $isProcess ? $this->processIndicators($process) : [],
            'expressibility' => $expr,
            'exprOk' => $exprOk,
            'coverage' => $cov,
            'runnable' => $runnable,
            'claim' => $this->claim(),
            'thesis' => $this->thesis(),
            'lifecycle' => $this->lifecycle($hasRules, $exprOk, $cov !== null),
            'nextAction' => $this->nextActionFor($isProcess, $expr, $cov, $runnable, $hasRules, $instrument, $granularity->value),
            'validationStatus' => $this->validationStatus($exprOk, $cov !== null, $runnable, $hasRules),
        ]);
    }

    /** @return array<int,array{label:string,text:string,note:string}> human-readable step lines for a Process. */
    private function sequenceLines(StrategyProcess $process): array
    {
        $out = [];
        foreach ($process->steps as $step) {
            if ($step->kind === StepKind::Exit) {
                $out[] = ['label' => 'Risk', 'text' => $this->riskText($step->risk ?? []), 'note' => $this->riskNote($step->risk ?? [])];

                continue;
            }
            $label = match ($step->kind) {
                StepKind::WaitFor => 'Wait for',
                StepKind::Mark => 'Mark «'.($step->anchor ?: 'anchor').'»',
                StepKind::EnterWhen => 'Enter when',
                default => 'Step',
            };
            $out[] = ['label' => $label, 'text' => $this->conditionText($step->condition ?? []), 'note' => $this->stepNote($step, $process->direction)];
        }

        return $out;
    }

    /** Plain-English gloss of a step — what it means for a trader. */
    private function stepNote($step, Direction $direction): string
    {
        $cond = $step->condition ?? [];
        $mode = isset($cond['any']) ? 'any' : 'all';
        $phrases = $this->joinPhrases(array_map(fn ($c) => $this->phrase($c), $cond[$mode] ?? []), $mode === 'any' ? 'or' : 'and');

        return match ($step->kind) {
            StepKind::WaitFor => 'Wait until '.$phrases.'.',
            StepKind::Mark => 'Mark the candle where '.$phrases.' — call it «'.($step->anchor ?: 'anchor').'».',
            StepKind::EnterWhen => 'Enter '.($direction === Direction::Bear ? 'short' : 'long').' the moment '.$phrases.'.',
            default => ucfirst($phrases).'.',
        };
    }

    /** @param string[] $phrases */
    private function joinPhrases(array $phrases, string $glue): string
    {
        $phrases = array_values(array_filter($phrases));
        if ($phrases === []) {
            return 'the condition holds';
        }
        if (count($phrases) === 1) {
            return $phrases[0];
        }
        $last = array_pop($phrases);

        return implode(', ', $phrases).' '.$glue.' '.$last;
    }

    private function phrase(array $c): string
    {
        $left = (string) ($c['left'] ?? '');
        $op = (string) ($c['op'] ?? '');
        $right = (string) ($c['right'] ?? '');

        // Candle-colour shorthands.
        if ($left === 'close' && $right === 'open') {
            return $op === 'lt' ? 'the candle is red (closes below its open)' : ($op === 'gt' ? 'the candle is green (closes above its open)' : 'close '.$this->opSymbol($op).' open');
        }
        // "No touch" of an indicator (a low holding above / a high holding below).
        if ($left === 'low' && in_array($op, ['gt', 'gte'], true) && ! is_numeric($right)) {
            return "the low stays above {$right} (price isn't touching it)";
        }
        if ($left === 'high' && in_array($op, ['lt', 'lte'], true) && ! is_numeric($right)) {
            return "the high stays below {$right} (price isn't touching it)";
        }

        return $this->operandEnglish($left).' '.$this->verbEnglish($op).' '.$this->operandEnglish($right);
    }

    private function operandEnglish(string $name): string
    {
        if (is_numeric($name)) {
            return $name;
        }
        if (str_contains($name, '.')) {
            [$anchor, $field] = explode('.', $name, 2);

            return $anchor === 'previous' ? "the previous candle's {$field}" : ($anchor === 'entry' ? "the entry candle's {$field}" : "«{$anchor}»'s {$field}");
        }

        return match ($name) {
            'open' => 'the open', 'high' => 'the high', 'low' => 'the low', 'close' => 'the close', 'volume' => 'volume',
            default => $name, // indicator name (ema5, rsi14…)
        };
    }

    private function verbEnglish(string $op): string
    {
        return match ($op) {
            'gt' => 'rises above', 'lt' => 'drops below', 'gte' => 'is at or above', 'lte' => 'is at or below',
            'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below', default => $op,
        };
    }

    private function riskNote(array $risk): string
    {
        $bits = [];
        if (isset($risk['stop']['anchor'])) {
            $a = $risk['stop']['anchor'];
            $where = $a === 'previous' ? "the previous candle's {$risk['stop']['field']}" : "«{$a}»'s {$risk['stop']['field']}";
            $bits[] = "park the stop just beyond {$where}";
        } elseif (isset($risk['stop']['pct'])) {
            $bits[] = "stop {$risk['stop']['pct']}% away";
        } elseif (isset($risk['stop']['points'])) {
            $bits[] = "stop {$risk['stop']['points']} points away";
        }
        if (isset($risk['target']['r_multiple'])) {
            $bits[] = "aim for {$risk['target']['r_multiple']}× the risk (a 1:{$risk['target']['r_multiple']} reward)";
        } elseif (isset($risk['target']['pct'])) {
            $bits[] = "target {$risk['target']['pct']}%";
        } elseif (isset($risk['target']['points'])) {
            $bits[] = "target {$risk['target']['points']} points";
        }

        return $bits === [] ? '' : ucfirst(implode('; ', $bits)).'.';
    }

    /** @return string[] */
    private function processIndicators(StrategyProcess $process): array
    {
        return array_map(
            fn ($i) => $i['name'].' = '.strtoupper((string) $i['fn']).(($i['period'] ?? null) ? '('.$i['period'].')' : ''),
            $process->indicators,
        );
    }

    private function conditionText(array $cond): string
    {
        $mode = isset($cond['any']) ? 'any' : 'all';
        $glue = $mode === 'any' ? ' OR ' : ' AND ';
        $parts = array_map(
            fn ($c) => trim(($c['left'] ?? '').' '.$this->opSymbol((string) ($c['op'] ?? '')).' '.(string) ($c['right'] ?? '')),
            $cond[$mode] ?? [],
        );

        return $parts === [] ? '—' : implode($glue, $parts);
    }

    private function opSymbol(string $op): string
    {
        return match ($op) {
            'gt' => '>', 'lt' => '<', 'gte' => '≥', 'lte' => '≤',
            'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below',
            default => $op,
        };
    }

    private function riskText(array $risk): string
    {
        $bits = [];
        if (isset($risk['stop'])) {
            $s = $risk['stop'];
            $bits[] = 'Stop = '.(isset($s['anchor']) ? $s['anchor'].'.'.($s['field'] ?? 'high') : (isset($s['pct']) ? $s['pct'].'%' : (isset($s['points']) ? $s['points'].' pts' : '—')));
        }
        if (isset($risk['target'])) {
            $t = $risk['target'];
            $bits[] = 'Target = '.(isset($t['r_multiple']) ? '1 : '.$t['r_multiple'] : (isset($t['pct']) ? $t['pct'].'%' : (isset($t['points']) ? $t['points'].' pts' : '—')));
        }

        return $bits === [] ? '—' : implode('  ·  ', $bits);
    }

    /** @return array{kind:string,title:string,body:string,cta:string,tab:?string,enabled:bool,hint:?string} */
    private function nextActionFor(bool $isProcess, $expr, ?array $cov, bool $runnable, bool $hasRules, string $instrument, string $granularity): array
    {
        if (! $isProcess) {
            return $this->nextAction($expr, $cov, $runnable, $hasRules, $instrument, $granularity);
        }

        return $cov !== null
            ? ['kind' => 'backtest', 'title' => 'Run a backtest', 'body' => 'Your sequence is built — backtest to see how it behaved.', 'cta' => 'Open Backtest', 'tab' => 'backtest', 'enabled' => true, 'hint' => null]
            : ['kind' => 'fix_data', 'title' => 'Fix the data gap', 'body' => "No candles are ingested for {$instrument} · {$granularity}.", 'cta' => 'How to ingest', 'tab' => null, 'enabled' => false, 'hint' => "php artisan dataset:ingest-candles --instrument={$instrument} --granularity={$granularity}"];
    }

    /** @return array{summary:?string,best:?string,worst:?string} */
    private function thesis(): array
    {
        $t = $this->strategy->metadata_json['thesis'] ?? [];

        return [
            'summary' => is_string($t['summary'] ?? null) ? $t['summary'] : null,
            'best' => is_string($t['best'] ?? null) ? $t['best'] : null,
            'worst' => is_string($t['worst'] ?? null) ? $t['worst'] : null,
        ];
    }

    /**
     * In-app validation progress. Only the first three stages are verifiable today; Backtested /
     * Forward Testing / Validated are reached once those features (steps 3–4) record real runs —
     * so they are shown as upcoming, never auto-claimed from the authored status label.
     *
     * @return array{stages:string[],current:int,blocked:bool,blockReason:?string}
     */
    private function lifecycle(bool $hasRules, bool $expressible, bool $hasData): array
    {
        $current = ! $hasRules ? 0 : (($expressible && $hasData) ? 2 : 1);
        $blocked = $hasRules && ! ($expressible && $hasData);

        return [
            'stages' => ['Draft', 'Encoded', 'Data Ready', 'Backtested', 'Forward Testing', 'Validated'],
            'current' => $current,
            'blocked' => $blocked,
            'blockReason' => ! $blocked ? null : (! $expressible ? 'rules not supported' : 'data not ingested'),
        ];
    }

    /**
     * Exactly one recommended next step, derived from real state.
     *
     * @return array{kind:string,title:string,body:string,cta:string,tab:?string,enabled:bool,hint:?string}
     */
    private function nextAction($expr, ?array $cov, bool $runnable, bool $hasRules, string $instrument, string $granularity): array
    {
        if (! $hasRules) {
            return ['kind' => 'encode', 'title' => 'Encode the rules', 'body' => 'This strategy has no entry conditions yet.', 'cta' => 'Edit rules', 'tab' => null, 'enabled' => false, 'hint' => null];
        }
        if (! $expr->ok) {
            return ['kind' => 'fix_rules', 'title' => 'Fix the strategy rules', 'body' => $expr->reason ?? 'A rule is not supported by the engine.', 'cta' => 'Edit rules', 'tab' => null, 'enabled' => false, 'hint' => null];
        }
        if ($cov === null) {
            return ['kind' => 'fix_data', 'title' => 'Fix the data gap', 'body' => "No candles are ingested for {$instrument} · {$granularity}.", 'cta' => 'How to ingest', 'tab' => null, 'enabled' => false, 'hint' => "php artisan dataset:ingest-candles --instrument={$instrument} --granularity={$granularity}"];
        }

        return ['kind' => 'backtest', 'title' => 'Run a backtest', 'body' => 'Rules are valid and data is present — backtest to see how it behaved.', 'cta' => 'Open Backtest', 'tab' => 'backtest', 'enabled' => true, 'hint' => null];
    }

    private function validationStatus(bool $expressible, bool $hasData, bool $runnable, bool $hasRules): string
    {
        return match (true) {
            ! $hasRules => 'Draft — no rules yet',
            ! $expressible => 'Blocked — rules not supported by the engine',
            ! $hasData => 'Awaiting data — candles not ingested',
            default => 'Data ready — not yet backtested',
        };
    }

    /**
     * The source's claim, coerced to a display string. `metadata_json.claim` may be a plain
     * string or a structured assertion like {metric, min, max} (e.g. a claimed win rate) — the
     * very thing the Lab exists to confront with data.
     */
    private function claim(): ?string
    {
        $claim = $this->strategy->metadata_json['claim'] ?? null;
        if (is_string($claim)) {
            return $claim;
        }
        if (! is_array($claim)) {
            return null;
        }

        $metric = isset($claim['metric']) ? str_replace('_', ' ', (string) $claim['metric']) : ($claim['text'] ?? null);
        if (! is_string($metric)) {
            return null;
        }

        $min = $claim['min'] ?? null;
        $max = $claim['max'] ?? null;

        return match (true) {
            $min !== null && $max !== null => "{$metric} {$min}–{$max}",
            $min !== null => "{$metric} ≥ {$min}",
            default => $metric,
        };
    }
}
