<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Actions\RecordChallengeAnswer;
use App\Domain\PublicLab\DTOs\LabStrategyPage;
use App\Domain\PublicLab\Enums\ChallengeChoice;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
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

    public function mount(string $market, string $id, int $entryMs, LabSnapshotRepository $snapshots): void
    {
        abort_unless($snapshots->strategy($id, $market)?->replayable($entryMs), 404);
        $this->market = $market;
        $this->strategyId = $id;
        $this->entryMs = $entryMs;
        $this->challenge = request()->boolean('challenge');
    }

    /** The visitor's answer at the pause; returns the crowd's split for this trade. */
    public function answer(string $choice, RecordChallengeAnswer $record): array
    {
        $pick = ChallengeChoice::tryFrom($choice);
        if (! $pick || ! $this->writeAllowed()) {
            return ['total' => 0, 'take_pct' => null];
        }

        return $record($this->page()->key().'__'.$this->entryMs, Visitor::id(request()), $pick);
    }

    public function render()
    {
        $page = $this->page();
        $trade = $page->replayable($this->entryMs) ?? abort(404);
        $all = $page->replayableTrades();
        usort($all, fn ($a, $b) => $a->entryMs() <=> $b->entryMs());
        $i = array_search($this->entryMs, array_map(fn ($t) => $t->entryMs(), $all), true);
        $link = fn ($t) => $t ? route('publiclab.trade', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $t->entryMs()]) : null;

        return view('livewire.public-lab.trade-story', [
            'page' => $page,
            'trade' => $trade,
            'paper' => in_array($trade, $page->paperTrades, true),
            'n' => $i + 1,
            'of' => count($all),
            'prev' => $link($all[$i - 1] ?? null),
            'next' => $link($all[$i + 1] ?? null),
            'replayUrl' => route('publiclab.replay', ['market' => $page->marketKey, 'id' => $page->id, 'entryMs' => $this->entryMs]),
        ])->title($page->name.' · trade of '.$trade->entryAt->timezone('Asia/Kolkata')->format('j M Y').' · TradeGenome Lab');
    }

    private function page(): LabStrategyPage
    {
        return app(LabSnapshotRepository::class)->strategy($this->strategyId, $this->market) ?? abort(404);
    }
}
