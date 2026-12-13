<?php

namespace App\Livewire\PublicLab;

use App\Domain\PublicLab\Actions\FlagRuleStep;
use App\Domain\PublicLab\Actions\RecordPrediction;
use App\Domain\PublicLab\DTOs\LabStrategyPage;
use App\Domain\PublicLab\Models\LabCreatorClaim;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\Visitor;
use App\Livewire\PublicLab\Concerns\LimitsVisitorWrites;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** One public strategy page (mockup 111 v2): the answer on one screen, every deeper part in a drawer or pop-up. */
#[Layout('layouts.lab')]
class StrategyPage extends Component
{
    use LimitsVisitorWrites;

    #[Locked]
    public string $market;

    #[Locked]
    public string $strategyId;

    public ?string $winBand = null;

    #[Locked]
    public ?string $card = null;

    public string $flagStep = '';

    public string $flagSays = '';

    public string $flagTime = '';

    public string $flagCredit = '';

    public ?string $flagDone = null;

    public string $claimName = '';

    public string $claimUrl = '';

    public string $claimEmail = '';

    public string $claimMessage = '';

    public ?string $claimDone = null;

    public function mount(string $market, string $id, LabSnapshotRepository $snapshots): void
    {
        abort_unless($snapshots->strategy($id, $market), 404);
        $this->market = $market;
        $this->strategyId = $id;
        $this->card = request()->query('card') === 'crowd' ? 'crowd' : null;
    }

    public function guess(bool $holdsUp, RecordPrediction $record): void
    {
        if ($this->writeAllowed()) {
            $record($this->page()->key(), Visitor::id(request()), $holdsUp, $this->winBand);
        }
    }

    public function flag(FlagRuleStep $flag): void
    {
        $page = $this->page();
        $steps = array_map(fn ($r) => $r['step'], $page->rules);
        $this->validate([
            'flagStep' => ['required', 'in:'.implode(',', $steps ?: ['-'])],
            'flagSays' => ['required', 'string', 'min:5', 'max:600'],
            'flagTime' => ['nullable', 'regex:/^\d{1,2}(:\d{2}){1,2}$/'],
            'flagCredit' => ['nullable', 'string', 'max:40'],
        ]);
        if (! $this->writeAllowed()) {
            $this->addError('flagSays', 'Too many flags from here in a minute. Try again shortly.');

            return;
        }
        try {
            $flag($page->key(), $page->version, $this->flagStep, $this->flagSays, $this->flagTime ?: null, $this->flagCredit ?: null, Visitor::id(request()));
        } catch (InvalidArgumentException $e) {
            $this->addError('flagSays', $e->getMessage());

            return;
        }
        $this->reset('flagSays', 'flagTime', 'flagCredit');
        $this->flagDone = 'Thanks: your flag is public as “under review”. An accepted fix becomes a new version beside this one.';
    }

    /** A creator claims the page of a strategy taken from their video or post (doc 111 §10.16); the owner answers by email. */
    public function claim(): void
    {
        $this->validate([
            'claimName' => ['required', 'string', 'min:2', 'max:80'],
            'claimUrl' => ['required', 'url:https', 'max:300'],
            'claimEmail' => ['required', 'email', 'max:160'],
            'claimMessage' => ['nullable', 'string', 'max:1000'],
        ]);
        if (! $this->writeAllowed()) {
            $this->addError('claimName', 'Too many messages from here in a minute. Try again shortly.');

            return;
        }
        LabCreatorClaim::query()->create([
            'strategy_key' => $this->page()->key(), 'name' => $this->claimName, 'profile_url' => $this->claimUrl,
            'email' => $this->claimEmail, 'message' => $this->claimMessage ?: null, 'visitor' => Visitor::id(request()),
        ]);
        $this->reset('claimName', 'claimUrl', 'claimEmail', 'claimMessage');
        $this->claimDone = 'Thanks. We will check the link and reply by email, usually within two working days.';
    }

    public function render(LabEngagementRepository $lab)
    {
        $page = $this->page();
        $mine = $lab->predictionOf($page->key(), Visitor::id(request()));
        $crowd = $mine ? $lab->predictionCrowd($page->key()) : null;
        $held = $page->heldUp();
        $right = $mine && $held !== null ? (bool) $mine->holds_up === $held : null;
        $crowdRight = $crowd && $held !== null && ($crowd['total'] ?? 0) > 0
            ? (int) round($held ? ($crowd['holds_up_pct'] ?? 0) : 100 - ($crowd['holds_up_pct'] ?? 0)) : null;

        return view('livewire.public-lab.strategy-page', [
            'page' => $page,
            'hasSessions' => $page->tag->lagDays <= 1 && app(LabSnapshotRepository::class)->sessionDates($page->id, $page->marketKey) !== [],
            'guessed' => $mine !== null,
            'mine' => $mine,
            'crowd' => $crowd,
            'right' => $right,
            'crowdRight' => $crowdRight,
            'beatCrowd' => $right === true && $crowdRight !== null && $crowdRight < 50 && ! empty($page->cover['crowd']),
            'flags' => $lab->flags($page->key()),
            'talk' => $lab->commentCounts($page->key()),
            'asked' => $lab->requestFor($page->key()),
            'reviewLeft' => $page->reviewHoursLeft(),
            'lessons' => array_values(array_filter(app(LabSnapshotRepository::class)->concepts(), fn ($c) => in_array($c['slug'], $page->concepts, true))),
            'curve' => $page->equityCurve
                ? self::line(array_map(fn ($p) => (float) $p[1], $page->equityCurve['points'] ?? []))
                : self::curve(array_map(fn ($t) => $t->r ?? 0.0, $page->paperTrades)),
            'curveLabel' => $page->equityCurve
                ? 'Backtest equity in '.($page->equityCurve['unit'] ?? 'R').', fees included, '.count($page->equityCurve['points'] ?? []).' trades'
                : 'Paper record in R, fees included, '.$page->paper->trades.' trades',
        ])->title($page->name.' · '.$page->marketName.' · TradeGenome Lab')
            ->layoutData(['og' => OpenGraph::for($page, route('publiclab.strategy', ['market' => $page->marketKey, 'id' => $page->id]), $this->card)]);
    }

    private function page(): LabStrategyPage
    {
        return app(LabSnapshotRepository::class)->strategy($this->strategyId, $this->market) ?? abort(404);
    }

    /** Cumulative R as SVG points in a 400 × 120 box (an empty string below two trades). */
    public static function curve(array $rs): string
    {
        $sum = 0.0;
        $pts = [0.0];
        foreach ($rs as $r) {
            $pts[] = $sum += $r;
        }

        return count($rs) < 2 ? '' : self::line($pts);
    }

    /** Already-cumulative values as SVG points in a 400 × 120 box. */
    public static function line(array $pts): string
    {
        if (count($pts) < 2) {
            return '';
        }
        $lo = min($pts);
        $hi = max($pts);
        $span = ($hi - $lo) ?: 1.0;
        $n = count($pts) - 1;

        return implode(' ', array_map(
            fn ($v, $i) => round(400 * $i / $n, 1).','.round(110 - 100 * ($v - $lo) / $span, 1),
            $pts, array_keys($pts),
        ));
    }
}
