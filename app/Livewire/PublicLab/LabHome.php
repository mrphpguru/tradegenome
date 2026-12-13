<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Actions\SubmitTestRequest;
use App\Domain\PublicLab\Actions\VoteForTestRequest;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\Concerns\LimitsVisitorWrites;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/** The public lab's front page: every tested strategy by its record after fees, the request queue (doc 111 §2). */
#[Layout('layouts.lab')]
class LabHome extends Component
{
    use LimitsVisitorWrites;

    #[Url(as: 'market')]
    public string $market = '';

    #[Url(as: 'open')]
    public string $open = '';

    public string $requestUrl = '';

    public string $creditName = '';

    public ?string $requestDone = null;

    public function requestTest(SubmitTestRequest $submit): void
    {
        $this->validate([
            'requestUrl' => ['required', 'url:https', 'max:500'],
            'creditName' => ['nullable', 'string', 'max:40'],
        ]);
        if (! $this->writeAllowed()) {
            $this->addError('requestUrl', 'Too many requests from here in a minute. Try again shortly.');

            return;
        }
        $request = $submit($this->requestUrl, Visitor::id(request()), $this->creditName ?: null);
        $this->reset('requestUrl', 'creditName');
        $line = app(LabEngagementRepository::class)->requestQueue(500)->pluck('id')->all();
        $at = array_search($request->id, $line, true);
        $place = $at === false ? '' : ' It is #'.($at + 1).' in the line.';
        $this->requestDone = ($request->wasRecentlyCreated
            ? 'Added to the queue with your vote.'
            : 'Already in the queue: your vote is counted.').$place;
    }

    public function vote(int $requestId, VoteForTestRequest $vote): void
    {
        if ($this->writeAllowed()) {
            $vote($requestId, Visitor::id(request()));
        }
    }

    public function render(LabSnapshotRepository $snapshots, LabEngagementRepository $lab)
    {
        $all = $snapshots->strategies();
        usort($all, fn ($a, $b) => [$b->backtest->netR !== null, $b->backtest->netR] <=> [$a->backtest->netR !== null, $a->backtest->netR]);
        $markets = collect($all)->mapWithKeys(fn ($s) => [$s->market => $s->marketLabel()])->all();
        $rows = $this->market === '' ? $all : array_values(array_filter($all, fn ($s) => $s->market === $this->market));

        return view('livewire.public-lab.home', [
            'rows' => $rows,
            'markets' => $markets,
            'publishedAt' => $snapshots->publishedAt(),
            'queue' => $lab->requestQueue(),
            'voted' => $lab->votedBy(Visitor::id(request())),
            'guessed' => $lab->guessedBy(Visitor::id(request())),
            'mine' => collect($lab->myRequests(Visitor::id(request())))->mapWithKeys(fn ($m) => [$m['request']->id => $m['position']])->all(),
            'tested' => $lab->recentlyTested()->map(fn ($r) => ['request' => $r, 'page' => collect($all)->first(fn ($s) => $s->key() === $r->strategy_key)])
                ->filter(fn ($t) => $t['page'] !== null)->values()->all(),
        ])->title('TradeGenome Lab: strategies tested in public');
    }
}
