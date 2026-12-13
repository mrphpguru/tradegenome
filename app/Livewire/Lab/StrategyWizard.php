<?php

namespace App\Livewire\Lab;

use App\Domain\Validation\Enums\ConfidenceTier;
use App\Domain\Validation\Models\StrategyDraft;
use App\Domain\Validation\Process\ProcessNarrator;
use App\Domain\Validation\Services\StudyLockService;
use App\Domain\Validation\Strategy\DraftRulesetTransformer;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use App\Domain\Validation\Strategy\StrategyNarrator;
use Livewire\Component;

/**
 * Strategy Creation Wizard (Phase 2): a research study — Draft → Validate → Lock. Autosaves to
 * a StrategyDraft so it's resumable; never exposes the DSL JSON; flags unsupported concepts
 * immediately as a DSL Gap; and refuses to Lock until the strategy is expressible AND the
 * Pillar 3 Law (why/where/when-fails/how-much) plus the full thesis are present.
 * docs/strategy-lab/STRATEGY_CREATION_WIZARD.md.
 */
class StrategyWizard extends Component
{
    public int $draftId;

    public int $step = 0;

    public bool $attemptedLock = false;

    public ?string $highlight = null;

    public const LAST_STEP = 8;

    // Identity / claim
    public ?string $name = null;

    public ?string $source = 'own_idea';

    public ?string $sourceUrl = null;

    public ?string $claimedEdge = null;

    public ?string $notes = null;

    public ?int $claimWinMin = null;

    public ?int $claimWinMax = null;

    public ?float $claimPf = null;

    // Market scope
    public ?string $instrument = null;

    public ?string $timeframe = 'm1';

    public ?string $direction = 'bull';

    public ?string $style = 'intraday';

    // Session-rule toggles (UI only) — the times themselves live in $rules['session'].
    public bool $sessionEnterOn = false;

    public bool $sessionNoEntryOn = false;

    public bool $sessionSquareOffOn = false;

    // Thesis
    public ?string $intent = null;

    public ?string $edgeThesis = null;

    public ?string $frequency = null;

    public ?string $holding = null;

    public ?string $predictedFailure = null;

    public array $regimeWorks = [];

    public array $regimeAvoid = [];

    public ?float $failMaxDd = null;

    public ?float $failMinPf = null;

    public ?float $failMaxDev = null;

    public ?float $failMinWin = null;

    public bool $failBeatFd = false;

    public ?string $capitalMode = null;

    public ?float $capitalAmount = null;

    public ?float $capitalPct = null;

    public ?int $confidence = null;

    // Performance expectations (Strategy Fingerprint) — trader's numbers, not engine outputs
    public ?float $expWinRate = null;

    public ?float $expPf = null;

    public ?float $expDrawdown = null;

    public ?int $expMonthlyTrades = null;

    // Position management (P3-M1) — entry allocation + one partial target + remainder runner.
    public ?int $posEntryQty = null;

    public string $posEntryUnit = 'lots';

    public bool $posPartialOn = false;

    public ?int $posPartialQty = null;

    public ?float $posPartialPoints = null;

    // Rules (friendly shape)
    public array $rules = [
        'indicators' => [],
        'entry' => ['mode' => 'all', 'conditions' => []],
        'exit' => ['signal' => ['mode' => 'any', 'conditions' => []], 'stop' => ['type' => 'none'], 'target' => ['type' => 'none'], 'time' => ['enabled' => false, 'bars' => null]],
        // Session timing — a clock, not a DSL operand. Intraday only; compiled to `time` gates.
        'session' => ['enterAfter' => null, 'noEntryAfter' => null, 'squareOffAt' => null],
    ];

    public function mount(?int $draft = null): void
    {
        $model = $draft !== null
            ? StrategyDraft::where('user_id', auth()->id())->findOrFail($draft)
            : StrategyDraft::create(['user_id' => auth()->id(), 'current_step' => 0]);

        $this->draftId = $model->id;
        $this->hydrateFrom($model);
    }

    public function next(): void
    {
        $this->step = min($this->step + 1, self::LAST_STEP);
        $this->highlight = null;
        $this->sync();
    }

    public function back(): void
    {
        $this->step = max($this->step - 1, 0);
        $this->highlight = null;
        $this->sync();
    }

    public function goTo(int $step): void
    {
        $this->step = max(0, min($step, self::LAST_STEP));
        $this->highlight = null;
        $this->sync();
    }

    /** Jump from a blocker straight to the step + field that fixes it, and highlight it. */
    public function focusBlocker(int $step, string $field): void
    {
        $this->step = max(0, min($step, self::LAST_STEP));
        $this->highlight = $field;
        $this->sync();
    }

    // Turning a session toggle off clears its time so it can't compile into a `time` gate.
    public function updatedSessionEnterOn($v): void
    {
        if (! $v) {
            $this->rules['session']['enterAfter'] = null;
        }
    }

    public function updatedSessionNoEntryOn($v): void
    {
        if (! $v) {
            $this->rules['session']['noEntryAfter'] = null;
        }
    }

    public function updatedSessionSquareOffOn($v): void
    {
        if (! $v) {
            $this->rules['session']['squareOffAt'] = null;
        }
    }

    // ---- rule builder ----
    public function addIndicator(): void
    {
        $this->rules['indicators'][] = ['fn' => 'ema', 'input' => 'close', 'period' => 20];
    }

    public function removeIndicator(int $i): void
    {
        unset($this->rules['indicators'][$i]);
        $this->rules['indicators'] = array_values($this->rules['indicators']);
    }

    public function addEntryCondition(): void
    {
        $this->rules['entry']['conditions'][] = ['left' => 'close', 'op' => 'gt', 'right' => '', 'rightNum' => ''];
    }

    public function removeEntryCondition(int $i): void
    {
        unset($this->rules['entry']['conditions'][$i]);
        $this->rules['entry']['conditions'] = array_values($this->rules['entry']['conditions']);
    }

    public function addExitCondition(): void
    {
        $this->rules['exit']['signal']['conditions'][] = ['left' => 'close', 'op' => 'lt', 'right' => '', 'rightNum' => '', 'consecutive' => false, 'bars' => 2];
    }

    public function removeExitCondition(int $i): void
    {
        unset($this->rules['exit']['signal']['conditions'][$i]);
        $this->rules['exit']['signal']['conditions'] = array_values($this->rules['exit']['signal']['conditions']);
    }

    public function lock(StudyLockService $locker)
    {
        $this->sync();
        $draft = StrategyDraft::where('user_id', auth()->id())->findOrFail($this->draftId);

        // Don't silently do nothing — if it isn't lockable, show the trader exactly what's left.
        if (! $locker->canLock($draft)) {
            $this->attemptedLock = true;
            $this->step = self::LAST_STEP;

            return null;
        }

        $strategy = $locker->lock($draft, auth()->user());

        return $this->redirectRoute('lab.strategy', $strategy, navigate: true);
    }

    public function render(
        StudyLockService $locker,
        StrategyExpressibility $expressibility,
        DraftRulesetTransformer $transformer,
        StrategyNarrator $narrator,
        ProcessNarrator $processNarrator,
    ) {
        $draft = $this->sync();

        $engineRuleset = $transformer->toEngineRuleset($this->effectiveRules(), (string) $this->direction);
        $hasEntry = collect($this->rules['entry']['conditions'] ?? [])->filter(fn ($c) => filled($c['right'] ?? null) || filled($c['rightNum'] ?? null))->isNotEmpty();
        $expr = $hasEntry ? $expressibility->check($engineRuleset) : null;

        // Live plain-English gloss of the entry/exit conditions, as the trader builds them.
        $entryClause = $processNarrator->clause($this->ruleTree($this->rules['entry'] ?? []));
        $exitClause = $processNarrator->clause($this->ruleTree($this->rules['exit']['signal'] ?? []));

        return view('livewire.lab.strategy-wizard', [
            'expressibility' => $expr,
            'blockers' => $locker->lockBlockers($draft),
            'canLock' => $locker->canLock($draft),
            'series' => $this->availableSeries($transformer),
            // Final-review only: rules in plain English (never raw JSON) + confidence tier.
            'narration' => $hasEntry ? $narrator->narrate($engineRuleset) : null,
            'confidenceTier' => ConfidenceTier::fromScore($this->confidence),
            'entryNote' => $entryClause === '' ? '' : 'Enter '.($this->direction === 'bear' ? 'short' : 'long').' the moment '.$entryClause.'.',
            'exitNote' => $exitClause === '' ? '' : 'Exit when '.$exitClause.'.',
        ]);
    }

    /**
     * Convert a wizard condition group ({mode, conditions:[{left,op,right,rightNum,consecutive,bars}]})
     * into the {all|any:[{left,op,right,...}]} tree the ProcessNarrator reads — merging the operand
     * pick (right) with the numeric field (rightNum).
     *
     * @return array<string,mixed>
     */
    private function ruleTree(array $group): array
    {
        $mode = ($group['mode'] ?? 'all') === 'any' ? 'any' : 'all';
        $conds = [];
        foreach ($group['conditions'] ?? [] as $c) {
            $num = $c['rightNum'] ?? '';
            $right = ($num !== '' && $num !== null) ? $num : ($c['right'] ?? '');
            $conds[] = [
                'left' => $c['left'] ?? '', 'op' => $c['op'] ?? '', 'right' => (string) $right,
                'consecutive' => ! empty($c['consecutive']), 'bars' => $c['bars'] ?? null,
            ];
        }

        return [$mode => $conds];
    }

    /**
     * The position plan in the stored generic shape, or null when no size is set (legacy
     * single-unit accounting). M1 emits at most one partial target tranche (only when it's valid
     * and leaves a runner) plus the remainder runner that exits on signal.
     */
    private function positionPlanArray(): ?array
    {
        $qty = (int) ($this->posEntryQty ?? 0);
        if ($qty < 1) {
            return null;
        }

        $exits = [];
        if ($this->posPartialOn
            && (int) $this->posPartialQty >= 1
            && (int) $this->posPartialQty < $qty
            && (float) $this->posPartialPoints > 0) {
            $exits[] = [
                'allocation' => ['mode' => 'fixed', 'value' => (int) $this->posPartialQty],
                'trigger' => ['type' => 'target', 'basis' => 'points', 'value' => (float) $this->posPartialPoints],
            ];
        }
        $exits[] = ['allocation' => ['mode' => 'remainder'], 'trigger' => ['type' => 'signal']];

        return [
            'entry' => ['quantity' => $qty, 'unit' => $this->posEntryUnit ?: 'lots'],
            'exits' => $exits,
            'overlays' => [],
        ];
    }

    /**
     * Session timing lives in its own card, never as a raw operand — so the engine ruleset and
     * persisted draft drop the session block entirely for non-intraday strategies.
     */
    private function effectiveRules(): array
    {
        $rules = $this->rules;
        if (($this->style ?? 'intraday') !== 'intraday') {
            $rules['session'] = ['enterAfter' => null, 'noEntryAfter' => null, 'squareOffAt' => null];
        }

        return $rules;
    }

    /** OHLCV + the indicators the trader has declared — the only valid condition operands. */
    private function availableSeries(DraftRulesetTransformer $transformer): array
    {
        $series = ['open', 'high', 'low', 'close', 'volume'];
        foreach ($this->rules['indicators'] ?? [] as $ind) {
            if (filled($ind['fn'] ?? null)) {
                $series[] = $transformer->indicatorName(strtolower($ind['fn']), $ind['period'] ?? null);
            }
        }

        return array_values(array_unique($series));
    }

    private function sync(): StrategyDraft
    {
        $draft = StrategyDraft::where('user_id', auth()->id())->findOrFail($this->draftId);
        $draft->update([
            'name' => $this->name, 'source' => $this->source, 'source_url' => $this->sourceUrl,
            'claimed_edge' => $this->claimedEdge, 'claim_win_min' => $this->claimWinMin,
            'claim_win_max' => $this->claimWinMax, 'claim_pf' => $this->claimPf, 'notes' => $this->notes,
            'instrument' => $this->instrument, 'timeframe' => $this->timeframe,
            'direction' => $this->direction, 'style' => $this->style,
            'intent' => $this->intent, 'edge_thesis' => $this->edgeThesis,
            'frequency_expectation' => $this->frequency, 'holding_expectation' => $this->holding,
            'regime_works' => $this->regimeWorks, 'regime_avoid' => $this->regimeAvoid,
            'failure_criteria' => [
                'max_drawdown_pct' => $this->failMaxDd, 'min_win_rate_pct' => $this->failMinWin,
                'min_profit_factor' => $this->failMinPf, 'beat_fd' => $this->failBeatFd,
                'max_forward_deviation_pct' => $this->failMaxDev,
            ],
            'capital_plan' => ['mode' => $this->capitalMode, 'amount' => $this->capitalAmount, 'portfolio_pct' => $this->capitalPct],
            'confidence' => $this->confidence, 'predicted_failure' => $this->predictedFailure,
            'expectations' => [
                'win_rate_pct' => $this->expWinRate, 'profit_factor' => $this->expPf,
                'monthly_trades' => $this->expMonthlyTrades, 'drawdown_pct' => $this->expDrawdown,
            ],
            'rules' => $this->effectiveRules(), 'position_plan' => $this->positionPlanArray(),
            'current_step' => $this->step,
        ]);

        return $draft;
    }

    private function hydrateFrom(StrategyDraft $d): void
    {
        $this->step = $d->current_step ?? 0;
        $this->name = $d->name;
        $this->source = $d->source ?? 'own_idea';
        $this->sourceUrl = $d->source_url;
        $this->claimedEdge = $d->claimed_edge;
        $this->claimWinMin = $d->claim_win_min;
        $this->claimWinMax = $d->claim_win_max;
        $this->claimPf = $d->claim_pf !== null ? (float) $d->claim_pf : null;
        $this->notes = $d->notes;
        $this->instrument = $d->instrument;
        $this->timeframe = $d->timeframe ?? 'm1';
        $this->direction = $d->direction ?? 'bull';
        $this->style = $d->style ?? 'intraday';
        $this->intent = $d->intent;
        $this->edgeThesis = $d->edge_thesis;
        $this->frequency = $d->frequency_expectation;
        $this->holding = $d->holding_expectation;
        $this->regimeWorks = $d->regime_works ?? [];
        $this->regimeAvoid = $d->regime_avoid ?? [];
        $f = $d->failure_criteria ?? [];
        $this->failMaxDd = $f['max_drawdown_pct'] ?? null;
        $this->failMinWin = $f['min_win_rate_pct'] ?? null;
        $this->failMinPf = $f['min_profit_factor'] ?? null;
        $this->failBeatFd = (bool) ($f['beat_fd'] ?? false);
        $this->failMaxDev = $f['max_forward_deviation_pct'] ?? null;
        $c = $d->capital_plan ?? [];
        $this->capitalMode = $c['mode'] ?? null;
        $this->capitalAmount = $c['amount'] ?? null;
        $this->capitalPct = $c['portfolio_pct'] ?? null;
        $this->confidence = $d->confidence;
        $this->predictedFailure = $d->predicted_failure;
        $e = $d->expectations ?? [];
        $this->expWinRate = $e['win_rate_pct'] ?? null;
        $this->expPf = $e['profit_factor'] ?? null;
        $this->expMonthlyTrades = $e['monthly_trades'] ?? null;
        $this->expDrawdown = $e['drawdown_pct'] ?? null;
        if (filled($d->rules)) {
            $this->rules = $d->rules;
        }
        $this->rules['session'] ??= ['enterAfter' => null, 'noEntryAfter' => null, 'squareOffAt' => null];
        $this->sessionEnterOn = filled($this->rules['session']['enterAfter'] ?? null);
        $this->sessionNoEntryOn = filled($this->rules['session']['noEntryAfter'] ?? null);
        $this->sessionSquareOffOn = filled($this->rules['session']['squareOffAt'] ?? null);

        $p = $d->position_plan ?? [];
        $this->posEntryQty = $p['entry']['quantity'] ?? null;
        $this->posEntryUnit = $p['entry']['unit'] ?? 'lots';
        foreach ($p['exits'] ?? [] as $tranche) {
            if (($tranche['trigger']['type'] ?? null) === 'target') {
                $this->posPartialOn = true;
                $this->posPartialQty = (int) ($tranche['allocation']['value'] ?? 0) ?: null;
                $this->posPartialPoints = (float) ($tranche['trigger']['value'] ?? 0) ?: null;
                break;
            }
        }
    }
}
