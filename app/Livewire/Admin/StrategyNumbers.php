<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\BacktestNumbers;
use App\Domain\Strategy\Support\StageTrades;
use App\Domain\Strategy\Support\TestRunTrades;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Component;

/**
 * Every number of a finished backtest, under its result on the strategy's screen (owner 26 Dec 2026: "bring complete
 * matrix"). All from BacktestNumbers. An option rule's starting capital is the largest margin one of its trades needed
 * (THE margin library, asked from Sentinel's builder job when the test is older than the library), or a higher amount
 * typed here. Its own component, so waiting for the margin never redraws the page.
 */
class StrategyNumbers extends Component
{
    private const WAIT_S = 30;

    private const YEARLY_FROM_MS = 30 * 86_400_000;

    #[Locked]
    public int $run;

    /** 'backtest' | 'paper' | 'live': whose trades (owner 31 Dec 2026). The capital is the backtest's, so the three compare. */
    #[Locked]
    public string $stage = 'backtest';

    /** Typed over the margin; kept for this browser session. */
    #[Session(key: 'strategy-capital.{run}')]
    public string $capital = '';

    /** The largest margin one trade needed, ₹. */
    #[Locked]
    public ?float $margin = null;

    #[Locked]
    public ?string $job = null;

    #[Locked]
    public float $asked = 0;

    #[Locked]
    public bool $failed = false;

    public function mount(BuilderJobs $jobs): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $r = StrategyTestRun::with('version')->findOrFail($this->run);
        if (! isset($r->result['money'])) {
            return;
        }
        $trades = array_values(array_filter(TestRunTrades::raw($r), fn ($t) => isset($t['net_inr'])));
        $kept = array_filter(array_column($trades, 'margin_inr'), 'is_numeric');
        if ($kept !== []) {
            $this->margin = (float) max($kept);

            return;
        }
        $keys = array_flip(['side', 'kind', 'strike', 'expiry', 'lots', 'qty', 'entry', 'entry_ms', 'iv', 'atm_ref']);
        $legs = array_map(fn ($t) => array_map(fn ($lg) => array_intersect_key($lg, $keys), array_values(array_filter($t['legs'] ?? [], fn ($lg) => empty($lg['again'])))), $trades);
        $got = $jobs->margins($r->id, $legs, (string) ($r->version?->ir['position']['underlying'] ?? ''), (int) auth()->id());
        if (isset($got['margins'])) {
            $this->take($got['margins']);
        } elseif (isset($got['job'])) {
            $this->job = $got['job'];
            $this->asked = microtime(true);
        } else {
            $this->failed = true;
        }
    }

    public function tick(BuilderJobs $jobs): void
    {
        if ($this->job === null) {
            return;
        }
        $r = $jobs->result($this->job);
        if ($r !== null) {
            $this->job = null;
            $this->take(($r['ok'] ?? false) ? (array) ($r['margins'] ?? []) : []);
        } elseif (microtime(true) - $this->asked > self::WAIT_S) {
            $this->job = null;
            $this->failed = true;
        }
    }

    public function useMargin(): void
    {
        $this->capital = '';
    }

    private function take(array $margins): void
    {
        $known = array_filter($margins, 'is_numeric');
        $this->margin = $known === [] ? null : (float) max($known);
        $this->failed = $known === [];
    }

    public function render()
    {
        $r = StrategyTestRun::with('version')->findOrFail($this->run);
        $ir = $r->version?->ir ?? [];
        $own = $this->stage === 'backtest';
        $set = $own || ! $r->version ? null : StageTrades::of($this->stage, $r->version, (string) $r->market);
        $rows = $own ? TestRunTrades::rows($r) : ($set['rows'] ?? []);
        $res = $own ? TestRunTrades::tested($r) : array_intersect_key($set ?? [], ['from_ms' => 1, 'to_ms' => 1]);
        $inr = $own ? isset($res['money']) : (bool) ($set['inr'] ?? false);
        $typed = (float) preg_replace('/[^\d.]/', '', $this->capital);
        $capital = $typed > 0 ? $typed : $this->margin;
        $n = BacktestNumbers::forRule($rows, $res, $ir, $r->market, $inr, $capital);
        // a few days turned into "a year" is no number: said only from a month on
        $brief = ! $own && $n !== null && $n['to_ms'] - $n['from_ms'] < self::YEARLY_FROM_MS;

        return view('livewire.admin.strategy-numbers', ['n' => $n, 'inr' => $inr, 'brief' => $brief, 'list' => $own ? $this->run : $this->stage.'-'.$this->run, 'missed' => $res['missed_days'] ?? 0, 'asked_days' => $res['asked_days'] ?? 0, 'short' => $inr && $typed > 0 && $this->margin !== null && $typed < $this->margin]);
    }
}
