<?php

namespace App\Livewire\Lab;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use Livewire\Component;

/**
 * Strategy Builder (Strategy Builder Phase 3, docs/strategy-lab/STRATEGY_BUILDER.md): the
 * sequence canvas where a trader composes a strategy as ordered step-cards — Wait-for · Mark ·
 * Enter-when + a Risk plan — and saves it as a StrategyProcess (no DSL, no JSON). On save it
 * stores the Process on a new StrategyDefinition and drops the trader on the detail page, where
 * the existing Backtest / Thesis-vs-Reality tabs run it via the state-machine evaluator.
 *
 * v1 is the working canvas (text operands + operator menus); polished operand pickers and the
 * candle-pattern "Glossary" are later. Starts pre-loaded with the rejection-short example.
 */
class StrategyBuilder extends Component
{
    public string $name = '';

    public string $direction = 'bear';

    public string $instrument = 'NIFTY';

    public string $timeframe = 'm5';

    /** @var array<int,array{name:string,fn:string,period:?int}> */
    public array $indicators = [];

    /** @var array<int,array{kind:string,anchor:string,conditions:array<int,array{left:string,op:string,right:string}>}> */
    public array $steps = [];

    public array $risk = [
        'stopKind' => 'anchor', 'stopAnchor' => 'previous', 'stopField' => 'high', 'stopValue' => '',
        'targetKind' => 'r', 'targetR' => '3', 'targetValue' => '',
    ];

    public ?string $error = null;

    public const OPERATORS = ['gt' => 'is above (>)', 'lt' => 'is below (<)', 'gte' => '≥', 'lte' => '≤', 'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below'];

    public const FNS = ['ema', 'sma', 'rsi', 'vwap', 'atr'];

    public const STEP_LABELS = ['wait_for' => 'Wait for', 'mark' => 'Mark a candle', 'enter_when' => 'When → Enter'];

    public function mount(): void
    {
        $this->loadRejectionExample();
    }

    public function addIndicator(): void
    {
        $this->indicators[] = ['name' => '', 'fn' => 'ema', 'period' => 20];
    }

    public function removeIndicator(int $i): void
    {
        unset($this->indicators[$i]);
        $this->indicators = array_values($this->indicators);
    }

    public function addStep(string $kind): void
    {
        $this->steps[] = ['kind' => $kind, 'anchor' => $kind === 'mark' ? 'rejection' : '', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => '']]];
    }

    public function removeStep(int $i): void
    {
        unset($this->steps[$i]);
        $this->steps = array_values($this->steps);
    }

    public function addCondition(int $i): void
    {
        $this->steps[$i]['conditions'][] = ['left' => 'close', 'op' => 'gt', 'right' => ''];
    }

    public function removeCondition(int $i, int $j): void
    {
        unset($this->steps[$i]['conditions'][$j]);
        $this->steps[$i]['conditions'] = array_values($this->steps[$i]['conditions']);
    }

    public function save()
    {
        $this->error = null;
        $this->validate([
            'name' => 'required|string|max:120',
            'instrument' => 'required|string',
            'timeframe' => 'required|string',
        ]);

        $enters = array_filter($this->steps, fn ($s) => $s['kind'] === 'enter_when');
        if (count($enters) !== 1) {
            $this->error = 'A strategy needs exactly one "When → Enter" step (found '.count($enters).').';

            return;
        }

        $process = new StrategyProcess(
            direction: Direction::from($this->direction),
            instrument: strtoupper(trim($this->instrument)),
            timeframe: $this->timeframe,
            indicators: $this->mappedIndicators(),
            steps: [...$this->mappedSteps(), ProcessStep::exit(risk: $this->mappedRisk())],
        );

        $strategy = StrategyDefinition::create([
            'name' => trim($this->name),
            'created_by' => auth()->id(),
            'influencer_id' => null,
            'instrument_scope' => [strtoupper(trim($this->instrument))],
            'timeframe' => $this->timeframe,
            'style' => Style::Intraday,
            'status' => StrategyStatus::Encoded,
            'ruleset' => [],
            'process_json' => $process->toArray(),
        ]);

        return $this->redirectRoute('lab.strategy', ['strategy' => $strategy->id], navigate: true);
    }

    /** @return array<int,array{name:string,fn:string,input:string,period:?int}> */
    private function mappedIndicators(): array
    {
        $out = [];
        foreach ($this->indicators as $ind) {
            if (trim((string) $ind['name']) === '') {
                continue;
            }
            $out[] = ['name' => trim((string) $ind['name']), 'fn' => (string) $ind['fn'], 'input' => 'close', 'period' => $ind['period'] !== null && $ind['period'] !== '' ? (int) $ind['period'] : null];
        }

        return $out;
    }

    /** @return ProcessStep[] */
    private function mappedSteps(): array
    {
        $steps = [];
        foreach ($this->steps as $s) {
            $cond = ['all' => array_map(fn ($c) => $this->comparison($c), $s['conditions'])];
            $steps[] = match ($s['kind']) {
                'wait_for' => ProcessStep::waitFor($cond),
                'mark' => ProcessStep::mark(trim($s['anchor']) ?: 'anchor', $cond),
                default => ProcessStep::enterWhen($cond),
            };
        }

        return $steps;
    }

    /** @return array{left:string,op:string,right:mixed} */
    private function comparison(array $c): array
    {
        $right = trim((string) $c['right']);

        return ['left' => trim((string) $c['left']), 'op' => $c['op'], 'right' => is_numeric($right) ? (float) $right : $right];
    }

    /** @return array<string,mixed> */
    private function mappedRisk(): array
    {
        $risk = [];
        $risk['stop'] = match ($this->risk['stopKind']) {
            'anchor' => ['anchor' => $this->risk['stopAnchor'], 'field' => $this->risk['stopField']],
            'pct' => ['pct' => (float) $this->risk['stopValue']],
            'points' => ['points' => (float) $this->risk['stopValue']],
            default => ['pct' => 1.0],
        };
        $risk['target'] = match ($this->risk['targetKind']) {
            'r' => ['r_multiple' => (float) $this->risk['targetR']],
            'pct' => ['pct' => (float) $this->risk['targetValue']],
            'points' => ['points' => (float) $this->risk['targetValue']],
            default => ['r_multiple' => 2.0],
        };

        return $risk;
    }

    public function loadRejectionExample(): void
    {
        $this->name = 'EMA5 Rejection Short';
        $this->direction = 'bear';
        $this->instrument = 'NIFTY';
        $this->timeframe = 'm5';
        $this->indicators = [['name' => 'ema5', 'fn' => 'ema', 'period' => 5]];
        $this->steps = [
            ['kind' => 'wait_for', 'anchor' => '', 'conditions' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema5']]],
            ['kind' => 'mark', 'anchor' => 'rej', 'conditions' => [['left' => 'close', 'op' => 'lt', 'right' => 'open']]],
            ['kind' => 'enter_when', 'anchor' => '', 'conditions' => [
                ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
            ]],
        ];
        $this->risk = ['stopKind' => 'anchor', 'stopAnchor' => 'previous', 'stopField' => 'high', 'stopValue' => '', 'targetKind' => 'r', 'targetR' => '3', 'targetValue' => ''];
    }

    public function loadCrossoverExample(): void
    {
        $this->name = 'EMA Crossover Long';
        $this->direction = 'bull';
        $this->instrument = 'NIFTY';
        $this->timeframe = 'm5';
        $this->indicators = [['name' => 'ema9', 'fn' => 'ema', 'period' => 9], ['name' => 'ema21', 'fn' => 'ema', 'period' => 21]];
        $this->steps = [
            ['kind' => 'enter_when', 'anchor' => '', 'conditions' => [['left' => 'ema9', 'op' => 'crosses_above', 'right' => 'ema21']]],
        ];
        $this->risk = ['stopKind' => 'pct', 'stopAnchor' => 'previous', 'stopField' => 'high', 'stopValue' => '1', 'targetKind' => 'r', 'targetR' => '2', 'targetValue' => ''];
    }

    public function render()
    {
        return view('livewire.lab.strategy-builder', [
            'operators' => self::OPERATORS,
            'fns' => self::FNS,
        ]);
    }
}
