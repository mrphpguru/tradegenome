<?php

namespace App\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDraft;
use App\Domain\Validation\Services\StudyLockService;
use App\Domain\Validation\Strategy\DraftRulesetTransformer;
use App\Domain\Validation\Strategy\StrategyExpressibility;
use Livewire\Component;

/**
 * Strategy Creation Wizard (Phase 2): a research study — Draft → Validate → Lock. Autosaves to
 * a StrategyDraft so it's resumable; never exposes the DSL JSON; flags unsupported concepts
 * immediately as a DSL Gap; and refuses to Lock until the strategy is expressible AND the
 * Pillar 3 Law (why/where/when-fails/how-much) plus the full thesis are present.
 * docs/STRATEGY_CREATION_WIZARD.md.
 */
class StrategyWizard extends Component
{
    public int $draftId;
    public int $step = 0;
    public const LAST_STEP = 7;

    // Identity / claim
    public ?string $name = null, $source = 'own_idea', $sourceUrl = null, $claimedEdge = null, $notes = null;
    public ?int $claimWinMin = null, $claimWinMax = null;
    public ?float $claimPf = null;

    // Market scope
    public ?string $instrument = null, $timeframe = 'm1', $direction = 'bull', $style = 'intraday';

    // Thesis
    public ?string $intent = null, $edgeThesis = null, $frequency = null, $holding = null, $predictedFailure = null;
    public array $regimeWorks = [], $regimeAvoid = [];
    public ?float $failMaxDd = null, $failMinPf = null, $failMaxDev = null, $failMinWin = null;
    public bool $failBeatFd = false;
    public ?string $capitalMode = null;
    public ?float $capitalAmount = null, $capitalPct = null;
    public ?int $confidence = null;

    // Performance expectations (Strategy Fingerprint) — trader's numbers, not engine outputs
    public ?float $expWinRate = null, $expPf = null, $expDrawdown = null;
    public ?int $expMonthlyTrades = null;

    // Rules (friendly shape)
    public array $rules = [
        'indicators' => [],
        'entry' => ['mode' => 'all', 'conditions' => []],
        'exit' => ['signal' => ['mode' => 'any', 'conditions' => []], 'stop' => ['type' => 'none'], 'target' => ['type' => 'none'], 'time' => ['enabled' => false, 'bars' => null]],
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
        $this->sync();
    }

    public function back(): void
    {
        $this->step = max($this->step - 1, 0);
        $this->sync();
    }

    public function goTo(int $step): void
    {
        $this->step = max(0, min($step, self::LAST_STEP));
        $this->sync();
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
        $this->rules['entry']['conditions'][] = ['left' => 'close', 'op' => 'gt', 'right' => ''];
    }

    public function removeEntryCondition(int $i): void
    {
        unset($this->rules['entry']['conditions'][$i]);
        $this->rules['entry']['conditions'] = array_values($this->rules['entry']['conditions']);
    }

    public function addExitCondition(): void
    {
        $this->rules['exit']['signal']['conditions'][] = ['left' => 'close', 'op' => 'lt', 'right' => '', 'consecutive' => false, 'bars' => 2];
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
        if (! $locker->canLock($draft)) {
            return;
        }
        $strategy = $locker->lock($draft, auth()->user());

        return $this->redirectRoute('lab.strategy', $strategy, navigate: true);
    }

    public function render(
        StudyLockService $locker,
        StrategyExpressibility $expressibility,
        DraftRulesetTransformer $transformer,
        \App\Domain\Validation\Strategy\StrategyNarrator $narrator,
    ) {
        $draft = $this->sync();

        $engineRuleset = $transformer->toEngineRuleset($this->rules, (string) $this->direction);
        $hasEntry = collect($this->rules['entry']['conditions'] ?? [])->filter(fn ($c) => filled($c['right'] ?? null))->isNotEmpty();
        $expr = $hasEntry ? $expressibility->check($engineRuleset) : null;

        return view('livewire.lab.strategy-wizard', [
            'expressibility' => $expr,
            'blockers' => $locker->lockBlockers($draft),
            'canLock' => $locker->canLock($draft),
            'series' => $this->availableSeries($transformer),
            // Final-review only: rules in plain English (never raw JSON) + confidence tier.
            'narration' => $hasEntry ? $narrator->narrate($engineRuleset) : null,
            'confidenceTier' => \App\Domain\Validation\Enums\ConfidenceTier::fromScore($this->confidence),
        ]);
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
            'rules' => $this->rules, 'current_step' => $this->step,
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
    }
}
