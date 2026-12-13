<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Actions\RecordChallengeAnswer;
use App\Domain\PublicLab\DTOs\LabStrategyPage;
use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\OwnStopOutcome;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\Concerns\LimitsVisitorWrites;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One past trade told on a real chart (owner 11 Dec 2026: "replay must be like sentinel"): Sentinel's own Story view
 * (viewer/static/story.js) fed from the published replay file. ?challenge=1 pauses at the setup and asks first.
 */
#[Layout('layouts.lab')]
class TradeStory extends Component
{
    use LimitsVisitorWrites;

    #[Locked]
    public string $market;

    #[Locked]
    public string $strategyId;

    #[Locked]
    public int $entryMs;

    #[Locked]
    public bool $challenge = false;

    /** ?shot=1&at=<ms>&theme=light|dark: the chart alone, frozen at one moment, for the publisher's rule-sheet pictures */
    public bool $shot = false;

    public ?int $atMs = null;

    public ?string $theme = null;

    public function mount(string $market, string $id, int $entryMs, LabSnapshotRepository $snapshots): void
    {
        abort_unless($snapshots->strategy($id, $market)?->replayable($entryMs), 404);
        $this->market = $market;
        $this->strategyId = $id;
        $this->entryMs = $entryMs;
        $this->challenge = request()->boolean('challenge');
        $this->shot = request()->boolean('shot');
        $this->atMs = request()->integer('at') ?: null;
        $this->theme = in_array(request()->query('theme'), ['light', 'dark'], true) ? request()->query('theme') : null;
        if ($this->shot) {
            $this->challenge = false;
        }
    }

    /**
     * The visitor's answer at the pause, with their own stop (× the rule's stop); returns the crowd's split, what the
     * trade gave with that stop and the visitor's running score (doc 111 §10.12).
     */
    public function answer(string $choice, LabSnapshotRepository $snapshots, LabEngagementRepository $lab, RecordChallengeAnswer $record, float $stop = 1.0): array
    {
        $pick = ChallengeChoice::tryFrom($choice);
        if (! $pick || ! $this->writeAllowed()) {
            return ['total' => 0, 'take_pct' => null];
        }
        $mult = in_array($stop, OwnStopOutcome::MULTS, true) ? $stop : 1.0;
        $page = $this->page();
        $trade = $page->replayable($this->entryMs);
        $you = null;
        if ($trade && $trade->r !== null && $trade->entry !== null && $trade->stop !== null) {
            $bars = $snapshots->replay($page->id, $page->marketKey, $this->entryMs)['bars'] ?? [];
            $you = OwnStopOutcome::of($bars, $trade->side, (float) $trade->entry, (float) $trade->stop, $trade->target !== null ? (float) $trade->target : null,
                $this->entryMs, (int) $trade->exitAt->getTimestampMs(), (float) $trade->r, $mult);
        }
        $visitor = Visitor::id(request());
        $again = $lab->challengeAnswered($page->key().'__'.$this->entryMs, $visitor);
        $crowd = $record($page->key().'__'.$this->entryMs, $visitor, $pick, $mult, $pick === ChallengeChoice::Take ? ($you['r'] ?? null) : null, $trade?->r);

        return $crowd + [
            'stop' => $mult,
            'you' => $you,
            'rule_r' => $trade?->r,
            'right' => $trade?->r === null ? null : ($pick === ChallengeChoice::Take) === ($trade->r > 0),
            'score' => $lab->challengeScore($visitor),
            'again' => $again,
        ];
    }

    public function render(LabEngagementRepository $lab)
    {
        $page = $this->page();
        $trade = $page->replayable($this->entryMs) ?? abort(404);
        $all = $page->replayableTrades();
        usort($all, fn ($a, $b) => $a->entryMs() <=> $b->entryMs());
        $i = array_search($this->entryMs, array_map(fn ($t) => $t->entryMs(), $all), true);
        $link = fn ($t) => $t ? route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $t->entryMs()]) : null;

        // the trade card's "where it sits": its place by R among the test's trades, and the test's own averages
        $rs = array_map(fn ($t) => $t->r ?? 0.0, $page->backtestTrades);
        rsort($rs);
        $rank = $trade->r !== null && $rs !== [] && ! in_array($trade, $page->paperTrades, true)
            ? ['n' => array_search($trade->r, $rs, true) + 1, 'of' => count($rs)] : null;
        $pick = array_values(array_filter($all, fn ($t) => $t->entryMs() !== $this->entryMs));

        return view('livewire.public-lab.trade-story', [
            'page' => $page,
            'trade' => $trade,
            'paper' => in_array($trade, $page->paperTrades, true),
            'n' => $i + 1,
            'of' => count($all),
            'prev' => $link($all[$i - 1] ?? null),
            'next' => $link($all[$i + 1] ?? null),
            'talk' => $lab->commentCounts($page->key())['by_trade'][$this->entryMs] ?? 0,
            'againUrl' => route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $this->entryMs, 'challenge' => 1]),
            'replayUrl' => route('publiclab.replay', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $this->entryMs]),
            'card' => [
                'rank' => $rank,
                'stats' => ['trades' => $page->backtest->trades, 'avg_r' => $page->backtest->avgR ?? ($page->backtest->trades && $page->backtest->netR !== null ? round($page->backtest->netR / $page->backtest->trades, 3) : null), 'win_pct' => $page->backtest->winPct],
                'trade' => ['entry' => $trade->entry, 'stop' => $trade->stop, 'target' => $trade->target, 'exit' => $trade->exit, 'r' => $trade->r, 'result' => $trade->result, 'side' => $trade->side,
                    'entry_ms' => $trade->entryMs(), 'exit_ms' => (int) $trade->exitAt->getTimestampMs(), 'what_if_1' => $trade->whatIf],
                'next' => $link($all[$i + 1] ?? null), 'prev' => $link($all[$i - 1] ?? null),
                'challenge' => $pick ? route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $pick[array_rand($pick)]->entryMs(), 'challenge' => 1]) : null,
                'back' => route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]),
                'title' => $page->name.' · '.$page->marketName,
                'tag' => $page->tag->label,
            ],
        ])->title($page->name.' · trade of '.$trade->entryAt->timezone('Asia/Kolkata')->format('j M Y').' · TradeGenome Lab');
    }

    private function page(): LabStrategyPage
    {
        return app(LabSnapshotRepository::class)->strategy($this->strategyId, $this->market) ?? abort(404);
    }
}
