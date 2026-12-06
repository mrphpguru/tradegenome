<?php

namespace App\Livewire\Lab;

use App\Domain\Validation\DTOs\CapitalPlan;
use App\Domain\Validation\DTOs\FailureCriteria;
use App\Domain\Validation\DTOs\RegimeExpectation;
use App\Domain\Validation\DTOs\StrategyThesisData;
use App\Domain\Validation\DTOs\ThesisExpectations;
use App\Domain\Validation\Enums\CapitalPlanMode;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\EdgeThesis;
use App\Domain\Validation\Enums\HoldingExpectation;
use App\Domain\Validation\Enums\PredictedFailure;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Enums\ThesisIntent;
use App\Domain\Validation\Enums\TradeFrequency;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyThesis;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use App\Domain\Validation\Process\ProcessNarrator;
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

    /** Invalidation: reset the half-built setup if ANY of these becomes true. @var array<int,array{left:string,op:string,right:string}> */
    public array $invalidation = [];

    /** Glossary: reusable candle-pattern terms defined by wick/body sliders. @var array<int,array{name:string,side:string,minWick:string,maxBody:string}> */
    public array $glossary = [];

    /** Timeout in bars — abandon the setup if it hasn't entered within N bars. Blank = no limit. */
    public string $timeout = '';

    public array $risk = [
        'stopKind' => 'anchor', 'stopAnchor' => 'previous', 'stopField' => 'high', 'stopValue' => '',
        'targetKind' => 'r', 'targetR' => '3', 'targetValue' => '',
    ];

    // Thesis — the pre-registered hypothesis (so the strategy gets a Thesis-vs-Reality verdict).
    public string $edge = 'mean_reversion';

    public array $worksRegimes = ['range_bound'];

    public array $avoidRegimes = ['trending_up'];

    public string $frequency = 'scalping';

    public string $holding = 'minutes';

    public int $confidence = 7;

    public string $predictedFailure = 'trend_disappeared';

    public string $expWin = '50';

    public string $expPf = '1.5';

    public string $expDd = '8';

    public string $expTrades = '40';

    public string $failDd = '12';

    public string $failWin = '40';

    public string $failPf = '1.0';

    public bool $failBeatFd = true;

    public ?string $error = null;

    /** Edit mode: the id of the strategy being edited (null = authoring a brand-new one). */
    public ?int $strategyId = null;

    public const OPERATORS = ['gt' => 'is above (>)', 'lt' => 'is below (<)', 'gte' => '≥', 'lte' => '≤', 'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below'];

    public const FNS = ['ema', 'sma', 'rsi', 'vwap', 'atr'];

    public const STEP_LABELS = ['wait_for' => 'Wait for', 'mark' => 'Mark a candle', 'enter_when' => 'When → Enter'];

    /**
     * Two modes (docs/archive/strategy-lab/strategy-factory/todo.md — the Clone → Builder deep link):
     * with `?strategy=<id>` (an own Process strategy — e.g. a just-cloned library entry) the canvas
     * opens hydrated from its process_json, ready to edit; otherwise it's a fresh authoring session
     * pre-loaded with the rejection example.
     */
    public function mount(?int $strategy = null): void
    {
        if ($strategy !== null && $strategy > 0) {
            $existing = StrategyDefinition::query()
                ->where('created_by', auth()->id())
                ->find($strategy);

            if ($existing !== null && ! empty($existing->process_json)) {
                $this->loadStrategy($existing);

                return;
            }
        }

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

    public function addTermCondition(int $i): void
    {
        $this->steps[$i]['conditions'][] = ['term' => $this->glossary[0]['name'] ?? ''];
    }

    public function removeCondition(int $i, int $j): void
    {
        unset($this->steps[$i]['conditions'][$j]);
        $this->steps[$i]['conditions'] = array_values($this->steps[$i]['conditions']);
    }

    public function addInvalidation(): void
    {
        $this->invalidation[] = ['left' => 'low', 'op' => 'lte', 'right' => ''];
    }

    public function removeInvalidation(int $i): void
    {
        unset($this->invalidation[$i]);
        $this->invalidation = array_values($this->invalidation);
    }

    public function addGlossaryTerm(): void
    {
        $this->glossary[] = ['name' => 'rejection', 'side' => 'top', 'minWick' => '50', 'maxBody' => '30'];
    }

    public function removeGlossaryTerm(int $i): void
    {
        unset($this->glossary[$i]);
        $this->glossary = array_values($this->glossary);
    }

    public function save()
    {
        $this->error = null;
        $this->validate([
            'name' => 'required|string|max:120',
            'instrument' => 'required|string',
            'timeframe' => 'required|string',
            'confidence' => 'integer|min:1|max:10',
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
            reset: $this->mappedReset(),
            timeoutBars: is_numeric($this->timeout) && (int) $this->timeout > 0 ? (int) $this->timeout : null,
            glossary: $this->mappedGlossary(),
        );

        // Edit mode: update the existing (own) strategy in place — never a second copy.
        if ($this->strategyId !== null) {
            $strategy = StrategyDefinition::query()
                ->where('created_by', auth()->id())
                ->findOrFail($this->strategyId);

            $strategy->update([
                'name' => trim($this->name),
                'instrument_scope' => [strtoupper(trim($this->instrument))],
                'timeframe' => $this->timeframe,
                'process_json' => $process->toArray(),
            ]);

            $this->syncThesis($strategy);

            return $this->redirectRoute('lab.strategy', ['strategy' => $strategy->id], navigate: true);
        }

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

        // Pre-register the thesis so the strategy gets a Thesis-vs-Reality verdict.
        StrategyThesis::record($strategy, auth()->user(), $this->buildThesisData());

        return $this->redirectRoute('lab.strategy', ['strategy' => $strategy->id], navigate: true);
    }

    /** The pre-registered thesis assembled from the form fields (shared by the create + edit paths). */
    private function buildThesisData(): StrategyThesisData
    {
        return new StrategyThesisData(
            intent: ThesisIntent::OwnIdea,
            edgeThesis: EdgeThesis::from($this->edge),
            frequency: TradeFrequency::from($this->frequency),
            holding: HoldingExpectation::from($this->holding),
            regime: new RegimeExpectation(
                works: array_values(array_filter(array_map(fn ($r) => Regime::tryFrom($r), $this->worksRegimes))),
                avoid: array_values(array_filter(array_map(fn ($r) => Regime::tryFrom($r), $this->avoidRegimes))),
            ),
            failureCriteria: new FailureCriteria(
                maxDrawdownPct: $this->num($this->failDd),
                minWinRatePct: $this->num($this->failWin),
                minProfitFactor: $this->num($this->failPf),
                beatFd: $this->failBeatFd,
            ),
            capitalPlan: new CapitalPlan(CapitalPlanMode::FixedAmount, 100000),
            confidence: $this->confidence,
            predictedFailure: PredictedFailure::from($this->predictedFailure),
            expectations: new ThesisExpectations(
                winRatePct: $this->num($this->expWin),
                profitFactor: $this->num($this->expPf),
                monthlyTrades: is_numeric($this->expTrades) ? (int) $this->expTrades : null,
                drawdownPct: $this->num($this->expDd),
            ),
        );
    }

    /**
     * Persist the (edited) thesis for an existing strategy. A locked thesis is the immutable Pillar-3
     * contract — leave it untouched. An unlocked one (e.g. a fresh library clone) is replaced with the
     * current form values, kept unlocked so the trader can still lock it deliberately in the Lab.
     */
    private function syncThesis(StrategyDefinition $strategy): void
    {
        $existing = $strategy->thesis;
        if ($existing !== null && $existing->isLocked()) {
            return;
        }

        $existing?->delete();
        StrategyThesis::record($strategy, auth()->user(), $this->buildThesisData(), lock: false);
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
            $cond = ['all' => array_map(fn ($c) => $this->conditionNode($c), $s['conditions'])];
            $steps[] = match ($s['kind']) {
                'wait_for' => ProcessStep::waitFor($cond),
                'mark' => ProcessStep::mark(trim($s['anchor']) ?: 'anchor', $cond),
                default => ProcessStep::enterWhen($cond),
            };
        }

        return $steps;
    }

    /** A condition row → either a {term:name} Glossary reference or a plain comparison. */
    private function conditionNode(array $c): array
    {
        return trim((string) ($c['term'] ?? '')) !== '' ? ['term' => trim((string) $c['term'])] : $this->comparison($c);
    }

    /**
     * Glossary rows → a name → condition-tree map over candle-geometry primitives. "Top" rejection
     * = a tall upper wick + a small body (price pushed up and refused); "bottom" mirrors it on the
     * low. Sliders are whole percents of the candle's range; the engine compares the *_pct series.
     *
     * @return array<string,array<string,mixed>>
     */
    private function mappedGlossary(): array
    {
        $out = [];
        foreach ($this->glossary as $t) {
            $name = trim((string) ($t['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $wick = ($t['side'] ?? 'top') === 'bottom' ? 'lower_wick_pct' : 'upper_wick_pct';
            $out[$name] = ['all' => [
                ['left' => $wick, 'op' => 'gte', 'right' => max(0.0, min(1.0, (float) ($t['minWick'] ?? 50) / 100))],
                ['left' => 'body_pct', 'op' => 'lte', 'right' => max(0.0, min(1.0, (float) ($t['maxBody'] ?? 30) / 100))],
            ]];
        }

        return $out;
    }

    private function num(string $v): ?float
    {
        return is_numeric($v) ? (float) $v : null;
    }

    /**
     * The operands a condition can reference, grouped for the pickers: raw price, candle-geometry
     * primitives, the indicators the trader defined, and the fields of any candle they Mark (plus
     * the implicit «previous» / «entry» anchors). The right-hand side of a comparison may also be a
     * plain number — that's handled by the free-typed input, not this list.
     *
     * @return array<string,string[]>
     */
    public function operandGroups(): array
    {
        $groups = [
            'Price' => ['open', 'high', 'low', 'close', 'volume'],
            'Candle shape' => ['body', 'range', 'upper_wick', 'lower_wick', 'upper_wick_pct', 'lower_wick_pct', 'body_pct'],
        ];

        $indicators = array_values(array_filter(array_map(fn ($ind) => trim((string) ($ind['name'] ?? '')), $this->indicators)));
        if ($indicators !== []) {
            $groups['Indicators'] = $indicators;
        }

        $anchors = array_filter(array_map(
            fn ($s) => trim((string) ($s['anchor'] ?? '')),
            array_filter($this->steps, fn ($s) => ($s['kind'] ?? '') === 'mark'),
        ));
        $fields = [];
        foreach (array_values(array_unique([...$anchors, 'previous', 'entry'])) as $a) {
            if ($a === '') {
                continue;
            }
            foreach (['high', 'low', 'open', 'close'] as $f) {
                $fields[] = "{$a}.{$f}";
            }
        }
        if ($fields !== []) {
            $groups['Marked candles'] = $fields;
        }

        return $groups;
    }

    /** Invalidation rows → an `any` condition tree (reset if ANY holds), or null when none are filled. */
    private function mappedReset(): ?array
    {
        $rows = array_values(array_filter(
            $this->invalidation,
            fn ($c) => trim((string) ($c['left'] ?? '')) !== '' && trim((string) ($c['right'] ?? '')) !== '',
        ));

        return $rows === [] ? null : ['any' => array_map(fn ($c) => $this->comparison($c), $rows)];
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

    /**
     * Hydrate the canvas from an existing Process strategy — the exact inverse of save(). Every
     * builder element (steps, anchors, glossary, invalidation, risk, indicators, thesis) is
     * reconstructed from process_json so the resulting state is identical to the one that produced
     * it. No parallel deserializer: each unmap* below mirrors one map* in the save pipeline.
     */
    public function loadStrategy(StrategyDefinition $strategy): void
    {
        $this->strategyId = $strategy->id;
        $this->name = (string) $strategy->name;

        $process = StrategyProcess::fromArray($strategy->process_json);
        $this->direction = $process->direction->value;
        $this->instrument = $process->instrument;
        $this->timeframe = $process->timeframe;
        $this->indicators = $this->unmapIndicators($process->indicators);
        $this->glossary = $this->unmapGlossary($process->glossary);
        [$this->steps, $risk] = $this->unmapSteps($process->steps);
        if ($risk !== null) {
            $this->risk = $risk;
        }
        $this->invalidation = $this->unmapReset($process->reset);
        $this->timeout = $process->timeoutBars !== null ? (string) $process->timeoutBars : '';

        $this->hydrateThesis($strategy->thesis);
    }

    /** Inverse of mappedIndicators(): drop the derived `input`, keep name/fn/period. */
    private function unmapIndicators(array $indicators): array
    {
        return array_map(fn ($i) => [
            'name' => (string) ($i['name'] ?? ''),
            'fn' => (string) ($i['fn'] ?? 'ema'),
            'period' => $i['period'] ?? null,
        ], $indicators);
    }

    /**
     * Inverse of mappedSteps() + the trailing Exit split: the Exit step becomes the risk block, the
     * rest become editable step-cards. @return array{0:array<int,array>,1:?array} [steps, risk]
     */
    private function unmapSteps(array $steps): array
    {
        $cards = [];
        $risk = null;
        foreach ($steps as $step) {
            if ($step->kind->value === 'exit') {
                $risk = $this->unmapRisk($step->risk ?? []);

                continue;
            }
            $cards[] = [
                'kind' => $step->kind->value,
                'anchor' => (string) ($step->anchor ?? ''),
                'conditions' => $this->unmapConditions($step->condition ?? []),
            ];
        }

        return [$cards, $risk];
    }

    /** Inverse of conditionNode()/comparison(): an {all:[…]} tree → editable rows (term or comparison). */
    private function unmapConditions(array $condition): array
    {
        $rows = [];
        foreach ($condition['all'] ?? [] as $node) {
            if (isset($node['term'])) {
                $rows[] = ['term' => (string) $node['term']];

                continue;
            }
            $rows[] = [
                'left' => (string) ($node['left'] ?? 'close'),
                'op' => (string) ($node['op'] ?? 'gt'),
                'right' => $this->scalarToInput($node['right'] ?? ''),
            ];
        }

        return $rows === [] ? [['left' => 'close', 'op' => 'gt', 'right' => '']] : $rows;
    }

    /** Inverse of mappedGlossary(): a name → geometry tree back to the wick/body slider rows. */
    private function unmapGlossary(array $glossary): array
    {
        $out = [];
        foreach ($glossary as $name => $tree) {
            $side = 'top';
            $minWick = '50';
            $maxBody = '30';
            foreach ($tree['all'] ?? [] as $c) {
                $pct = (string) (int) round(((float) ($c['right'] ?? 0)) * 100);
                match ($c['left'] ?? '') {
                    'lower_wick_pct' => [$side, $minWick] = ['bottom', $pct],
                    'upper_wick_pct' => [$side, $minWick] = ['top', $pct],
                    'body_pct' => $maxBody = $pct,
                    default => null,
                };
            }
            $out[] = ['name' => (string) $name, 'side' => $side, 'minWick' => $minWick, 'maxBody' => $maxBody];
        }

        return $out;
    }

    /** Inverse of mappedReset(): an {any:[…]} tree → invalidation rows. */
    private function unmapReset(?array $reset): array
    {
        return array_map(fn ($c) => [
            'left' => (string) ($c['left'] ?? 'low'),
            'op' => (string) ($c['op'] ?? 'lte'),
            'right' => $this->scalarToInput($c['right'] ?? ''),
        ], $reset['any'] ?? []);
    }

    /** Inverse of mappedRisk(): the {stop,target} block → the builder's flat risk form. */
    private function unmapRisk(array $risk): array
    {
        $out = ['stopKind' => 'anchor', 'stopAnchor' => 'previous', 'stopField' => 'high', 'stopValue' => '', 'targetKind' => 'r', 'targetR' => '3', 'targetValue' => ''];

        $stop = $risk['stop'] ?? [];
        if (isset($stop['anchor'])) {
            $out['stopKind'] = 'anchor';
            $out['stopAnchor'] = (string) $stop['anchor'];
            $out['stopField'] = (string) ($stop['field'] ?? 'high');
        } elseif (isset($stop['pct'])) {
            $out['stopKind'] = 'pct';
            $out['stopValue'] = $this->scalarToInput($stop['pct']);
        } elseif (isset($stop['points'])) {
            $out['stopKind'] = 'points';
            $out['stopValue'] = $this->scalarToInput($stop['points']);
        }

        $target = $risk['target'] ?? [];
        if (isset($target['r_multiple'])) {
            $out['targetKind'] = 'r';
            $out['targetR'] = $this->scalarToInput($target['r_multiple']);
        } elseif (isset($target['pct'])) {
            $out['targetKind'] = 'pct';
            $out['targetValue'] = $this->scalarToInput($target['pct']);
        } elseif (isset($target['points'])) {
            $out['targetKind'] = 'points';
            $out['targetValue'] = $this->scalarToInput($target['points']);
        }

        return $out;
    }

    /** Reverse of the StrategyThesis::record() mapping in buildThesisData() — fill the thesis fields. */
    private function hydrateThesis(?StrategyThesis $thesis): void
    {
        if ($thesis === null) {
            return;
        }

        $this->edge = $thesis->edge_thesis?->value ?? $this->edge;
        $this->frequency = $thesis->frequency_expectation?->value ?? $this->frequency;
        $this->holding = $thesis->holding_expectation?->value ?? $this->holding;
        $this->confidence = $thesis->confidence ?? $this->confidence;
        $this->predictedFailure = $thesis->predicted_failure?->value ?? $this->predictedFailure;

        $regime = $thesis->regime();
        $this->worksRegimes = array_map(fn ($r) => $r->value, $regime->works);
        $this->avoidRegimes = array_map(fn ($r) => $r->value, $regime->avoid);

        $exp = $thesis->expectations();
        $this->expWin = $this->scalarToInput($exp->winRatePct);
        $this->expPf = $this->scalarToInput($exp->profitFactor);
        $this->expTrades = $this->scalarToInput($exp->monthlyTrades);
        $this->expDd = $this->scalarToInput($exp->drawdownPct);

        $fail = $thesis->failureCriteria();
        $this->failDd = $this->scalarToInput($fail->maxDrawdownPct);
        $this->failWin = $this->scalarToInput($fail->minWinRatePct);
        $this->failPf = $this->scalarToInput($fail->minProfitFactor);
        $this->failBeatFd = $fail->beatFd;
    }

    /** Render a stored scalar back into a text-input value (null → '', whole floats drop the .0). */
    private function scalarToInput(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        if (is_float($v) && $v == (int) $v) {
            return (string) (int) $v;
        }

        return (string) $v;
    }

    public function loadRejectionExample(): void
    {
        $this->name = 'EMA5 Rejection Short';
        $this->direction = 'bear';
        $this->instrument = 'NIFTY';
        $this->timeframe = 'm5';
        $this->indicators = [['name' => 'ema5', 'fn' => 'ema', 'period' => 5]];
        // «rejection» = a top-heavy wick candle: ≥50% of the candle is upper wick, ≤30% is body.
        $this->glossary = [['name' => 'rejection', 'side' => 'top', 'minWick' => '50', 'maxBody' => '30']];
        $this->steps = [
            ['kind' => 'wait_for', 'anchor' => '', 'conditions' => [['left' => 'low', 'op' => 'gt', 'right' => 'ema5']]],
            ['kind' => 'mark', 'anchor' => 'rej', 'conditions' => [['term' => 'rejection']]],
            ['kind' => 'enter_when', 'anchor' => '', 'conditions' => [
                ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
            ]],
        ];
        $this->risk = ['stopKind' => 'anchor', 'stopAnchor' => 'previous', 'stopField' => 'high', 'stopValue' => '', 'targetKind' => 'r', 'targetR' => '6', 'targetValue' => ''];
        // Reset the setup the moment price falls back and touches EMA5 — the rejection premise is dead.
        $this->invalidation = [['left' => 'low', 'op' => 'lte', 'right' => 'ema5']];
        $this->timeout = '';
        $this->edge = 'mean_reversion';
        $this->worksRegimes = ['range_bound'];
        $this->avoidRegimes = ['trending_up'];
        $this->frequency = 'scalping';
        $this->holding = 'minutes';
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
        $this->invalidation = [];
        $this->glossary = [];
        $this->timeout = '';
        $this->edge = 'trend_persistence';
        $this->worksRegimes = ['trending_up'];
        $this->avoidRegimes = ['range_bound'];
        $this->frequency = 'intraday';
        $this->holding = 'hours';
    }

    public function render(ProcessNarrator $narrator)
    {
        // Live plain-English gloss of each step + the risk plan, as the trader builds.
        $stepNotes = [];
        foreach ($this->steps as $i => $s) {
            $stepNotes[$i] = $narrator->narrate($s['kind'], ['all' => $s['conditions'] ?? []], $this->direction, $s['anchor'] ?? null);
        }

        $operandGroups = $this->operandGroups();

        return view('livewire.lab.strategy-builder', [
            'stepNotes' => $stepNotes,
            'invalidationNote' => $narrator->clause(['any' => $this->invalidation]),
            'riskNote' => $narrator->narrateRisk($this->mappedRisk()),
            'operators' => self::OPERATORS,
            'operandGroups' => $operandGroups,
            'operandList' => array_values(array_unique(array_merge(...array_values($operandGroups)))),
            'fns' => self::FNS,
            'edges' => collect(EdgeThesis::cases())->mapWithKeys(fn ($e) => [$e->value => $e->label()])->all(),
            'regimes' => collect(Regime::cases())->reject(fn ($r) => $r === Regime::Unknown)->mapWithKeys(fn ($r) => [$r->value => $r->label()])->all(),
            'frequencies' => collect(TradeFrequency::cases())->mapWithKeys(fn ($f) => [$f->value => $f->label()])->all(),
            'holdings' => collect(HoldingExpectation::cases())->mapWithKeys(fn ($h) => [$h->value => $h->label()])->all(),
            'failures' => collect(PredictedFailure::cases())->mapWithKeys(fn ($f) => [$f->value => $f->label()])->all(),
        ]);
    }
}
