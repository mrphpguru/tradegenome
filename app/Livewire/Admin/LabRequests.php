<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Actions\QueueChangeChecks;
use App\Domain\PublicLab\Actions\QueueExamDays;
use App\Domain\PublicLab\Actions\RetireRuleDraft;
use App\Domain\PublicLab\Actions\SaveBuiltRule;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\PublicLab\Support\ExamDays;
use App\Domain\PublicLab\Support\RuleDraftList;
use App\Domain\PublicLab\Support\SearchDesk;
use App\Domain\PublicLab\Support\VersionScreen;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\QueueTestRun;
use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Support\BacktestNumbers;
use App\Domain\Strategy\Support\LiveGate;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\Strategy\Support\StageTrades;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Models\User;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The owner's test-request queue (doc 111 §10.14, owner 13 Dec 2026): move a request along and, once tested, point it
 * at the published strategy page so that page says "tested because N of you asked". Rule drafts (SB-3, mockup 114): the
 * AI's reading of a requested video as rule blocks, which the owner approves, changes or declines here or on Telegram.
 * The page opens on the list of every draft (mockup 123, owner 26 Dec 2026: RuleDraftList); ?draft=N opens one on its own
 * screen. Once approved, that screen is the strategy's control panel (mockup 115): stage bar, Test now with a period,
 * the test runs and their result, and the history of every decision; a strategy with several versions opens on all of
 * them side by side (mockup 128: VersionScreen). Visitors' requests are the second tab.
 */
#[Layout('components.app-layout')]
class LabRequests extends Component
{
    private const PAGE = 15;

    /** 'strategies' | 'requests'; empty = the site's default (the public server has no drafts). */
    #[Url]
    public string $view = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $market = '';

    #[Url(except: 'date')]
    public string $sort = 'date';

    public int $shown = self::PAGE;

    /** @var array<int, string> request id => strategy key chosen in the row */
    public array $link = [];

    public ?string $done = null;

    #[Url(as: 'draft')]
    public ?int $draftId = null;

    /** Whose numbers the approved strategy's screen shows: 'backtest' | 'paper' | 'live' (owner 31 Dec 2026). */
    #[Url(as: 'stage', except: 'backtest')]
    public string $shownStage = 'backtest';

    public string $note = '';

    /** The question on screen before a strategy on paper is archived or any is deleted: [draft id, 'archive' | 'delete']. */
    #[Locked]
    public ?array $asking = null;

    /** The same question for several rows: ['ids', 'names', 'left' = how many need their own question]. */
    #[Locked]
    public ?array $askingMany = null;

    /** The line at the bottom after archive / restore / delete; `undo` = the draft it can restore. */
    #[Locked]
    public ?array $toast = null;

    public string $testMarket = '';

    public string $testPeriod = 'all';

    public string $testFrom = '';

    public string $testTo = '';

    public function testNow(QueueTestRun $queue): void
    {
        $version = $this->current()?->version ?? abort(404);
        $market = $this->testMarket ?: ($version->ir['market'] ?? '');
        $this->run(fn () => $queue($version, $market, $this->testPeriod, auth()->user(), $this->testFrom ?: null, $this->testTo ?: null),
            'Test queued: '.(QueueTestRun::MARKETS[$market][0] ?? $market).', '.lcfirst(QueueTestRun::PERIODS[$this->testPeriod] ?? '').'. It starts as soon as the T40 is free.');
    }

    public function updated(string $name): void
    {
        if (in_array($name, ['search', 'market', 'sort'], true)) {
            $this->shown = self::PAGE;
        }
    }

    public function show(string $group): void
    {
        $this->status = isset(RuleDraftList::GROUPS[$group]) ? $group : '';
        $this->shown = self::PAGE;
    }

    public function showStage(string $stage): void
    {
        $this->shownStage = $stage;
    }

    public function sortBy(string $by): void
    {
        $this->sort = isset(RuleDraftList::SORTS[$by]) ? $by : 'date';
        $this->shown = self::PAGE;
    }

    public function more(): void
    {
        $this->shown += self::PAGE;
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'market', 'status', 'shown');
    }

    /** "Run backtest" on a row: the official test (all our data) on the rule's own market. */
    public function backtest(int $id, QueueTestRun $queue): void
    {
        $draft = LabRuleDraft::with('version')->findOrFail($id);
        $version = $draft->version ?? abort(404);
        $market = (string) ($version->ir['market'] ?? '');
        $queued = 'Backtest queued: '.($version->ir['name'] ?? 'Draft #'.$id).'. It starts as soon as the T40 is free.';
        if (StrategyTestRun::where(['strategy_version_id' => $version->id, 'market' => $market, 'kind' => StrategyTestRun::OFFICIAL, 'status' => TestRunStatus::Queued->value])->exists()) {
            $this->done = $queued;  // pressed twice: the first press did it

            return;
        }
        $this->done = null;
        $this->run(fn () => $queue($version, $market, 'all', auth()->user()), $queued, $draft);
    }

    /** One tap; a strategy on paper is asked about first, because its paper trading stops. */
    public function archive(int $id, RetireRuleDraft $retire): void
    {
        if (! $draft = $this->retiring($id)) {
            return;
        }
        $paper = $retire->preview($draft)['on_paper'];
        if ($paper && $this->asking !== [$id, 'archive'] && $this->asking !== [$id, 'delete']) {
            $this->asking = [$id, 'archive'];

            return;
        }
        $retire->archive($draft, auth()->user());
        $this->retired($paper ? 'Archived. Paper trading stopped.' : 'Archived.', $id);
    }

    public function restore(int $id, RetireRuleDraft $retire): void
    {
        if ($draft = $this->retiring($id)) {
            $retire->restore($draft);
            $this->retired('Restored.');
        }
    }

    /**
     * A new name for the strategy (owner 1 Jan 2027: "why not give pencil button to save name"): the strategy's own name and
     * every draft of it, so the list and the next version carry it. A saved version's rule is never changed (SB-3), so a
     * version on paper keeps the name it was saved with until the next one.
     */
    public function rename(int $id, string $name): void
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80) {
            $this->addError('rename', 'A name needs 3 to 80 characters.');

            return;
        }
        $draft = $this->retiring($id);
        if (! $draft) {
            return;
        }
        $strategy = $draft->version?->strategy;
        $drafts = $strategy ? LabRuleDraft::whereHas('version', fn ($q) => $q->where('strategy_id', $strategy->id))->get()->push($draft)->unique('id') : collect([$draft]);
        foreach ($drafts as $d) {
            if (is_array($d->ir)) {
                $d->forceFill(['ir' => ['name' => $name] + $d->ir])->save();
            }
        }
        $strategy?->forceFill(['name' => $name])->save();
        $this->done = 'Renamed to '.$name.'.';
    }

    public function askDelete(int $id): void
    {
        $this->asking = $this->retiring($id) ? [$id, 'delete'] : null;
    }

    public function delete(int $id, RetireRuleDraft $retire): void
    {
        if ($draft = $this->retiring($id)) {
            abort_unless($this->asking === [$id, 'delete'], 422);
            $retire->delete($draft, auth()->user());
            $this->retired('Deleted.');
        }
    }

    /** Several rows at once. One on paper is left for its own question, because its paper trading would stop. */
    public function archiveMany(array $ids, RetireRuleDraft $retire): void
    {
        [$paper, $free] = $this->many($ids)->partition(fn ($d) => $retire->preview($d)['on_paper']);
        $free->each(fn ($d) => $retire->archive($d, auth()->user()));
        $this->retired('Archived '.$free->count().'.'.($paper->isEmpty() ? '' : ' '.$paper->count().' on paper left as '.($paper->count() === 1 ? 'it is' : 'they are').': archive '.($paper->count() === 1 ? 'it' : 'them').' one by one.'));
    }

    /** Delete is always asked about first; on paper or with real trades in the journal = its own question, not this one. */
    public function askDeleteMany(array $ids, RetireRuleDraft $retire): void
    {
        [$own, $free] = $this->many($ids)->partition(function ($d) use ($retire) {
            $p = $retire->preview($d);

            return $p['on_paper'] || $p['real_trades'] > 0;
        });
        if ($free->isEmpty()) {
            $this->retired($own->isEmpty() ? 'They are already deleted.' : 'Nothing deleted: on paper, or with real trades in your journal. Delete those one by one.');

            return;
        }
        $one = $free->count() > 1 && $free->every(fn ($d) => $d->version !== null) && $free->pluck('version.strategy_id')->unique()->count() === 1;
        $this->askingMany = ['ids' => $free->pluck('id')->all(), 'left' => $own->count(), 'of' => $one ? RetireRuleDraft::name($free->last()) : null,
            'names' => $free->map(fn ($d) => $one ? 'Version '.$d->version->version_number : RetireRuleDraft::name($d))->all()];
    }

    public function deleteMany(RetireRuleDraft $retire): void
    {
        if ($this->askingMany === null) {  // pressed twice: the first press did it
            return;
        }
        $gone = $this->many($this->askingMany['ids'])->each(fn ($d) => $retire->delete($d, auth()->user()))->count();
        $this->retired('Deleted '.$gone.'.');
    }

    /** @return Collection<int, LabRuleDraft> */
    private function many(array $ids): Collection
    {
        abort_if((bool) config('public_lab.site_only'), 404);

        return LabRuleDraft::with('version')->whereIn('id', array_map('intval', array_slice($ids, 0, 200)))->get();
    }

    public function cancelAsk(): void
    {
        $this->reset('asking', 'askingMany');
    }

    /** The draft, or null when it is already gone (pressed twice, or deleted in another tab). */
    private function retiring(int $id): ?LabRuleDraft
    {
        abort_if((bool) config('public_lab.site_only'), 404);
        $draft = LabRuleDraft::with('version')->find($id);
        if (! $draft) {
            $this->retired('It is already deleted.');
        }

        return $draft;
    }

    private function retired(string $text, ?int $undo = null): void
    {
        $this->reset('asking', 'askingMany', 'draftId', 'done');
        $this->dispatch('rows-retired');
        $this->toast = ['text' => $text, 'undo' => $undo, 'n' => ($this->toast['n'] ?? 0) + 1];
    }

    public function pick(int $choice, int $option, DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $c = $draft->choices[$choice] ?? abort(422);
        $this->run(fn () => $decide->change($draft, $c['at'], $c['options'][$option] ?? abort(422)), 'Changed: '.$c['question']);
    }

    public function decide(string $decision, DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $note = trim($this->note) ?: null;
        $this->run(fn () => match ($decision) {
            'approve' => $decide->approve($draft, auth()->user(), $note),
            'reject' => $decide->decline($draft, LabDraftStatus::Rejected, auth()->user(), $note),
            'needs_person' => $decide->decline($draft, LabDraftStatus::NeedsPerson, auth()->user(), $note),
            default => abort(422),
        }, 'Draft #'.$draft->id.': '.match ($decision) {
            'approve' => 'approved. Test it now below; otherwise the nightly run tests it.',
            'reject' => 'marked not testable as written.',
            default => 'marked as needing a person.',
        });
        $this->note = '';
    }

    public function reopen(DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $this->run(fn () => $decide->reopen($draft), 'Draft #'.$draft->id.' reopened. It waits for your decision again.');
    }

    public function paper(string $market, bool $start, ChangeStrategyStage $change): void
    {
        $version = $this->current()?->version ?? abort(404);
        $name = QueueTestRun::MARKETS[$market][0] ?? abort(422);
        $this->run(fn () => $change($version, $market, $start ? StrategyStage::Paper : StrategyStage::Paused, auth()->user(), trim($this->note) ?: null),
            $start ? 'Paper trading started on '.$name.'. Sentinel takes every setup on paper from the next candle and sends the Telegram cards.' : 'Paper trading paused on '.$name.'.');
        $this->note = '';
    }

    /** Another version of the strategy that is open (mockup 128). */
    public function version(int $id): void
    {
        $this->draftId = $id;
        $this->reset('done', 'note', 'testMarket', 'testPeriod', 'testFrom', 'testTo');
    }

    /** "Measure each change": the version before with one single change each, tested after everything that waits. */
    public function measure(QueueChangeChecks $checks): void
    {
        $draft = $this->current() ?? abort(404);
        $this->run(fn () => $checks($draft->version ?? abort(404), (string) ($draft->ir['market'] ?? ''), auth()->user()), 'Each change is tested on its own now. The numbers appear below.');
    }

    /** The trades of the final exam this version sat, for it and the version it was compared with. */
    public function examDays(QueueExamDays $queue): void
    {
        $draft = $this->current() ?? abort(404);
        $this->run(fn () => $queue($draft, auth()->user()), 'Sentinel is pricing the exam days. They appear below in a few seconds.');
    }

    private function run(callable $f, string $done, ?LabRuleDraft $draft = null): bool
    {
        try {
            if (($draft ?? $this->current())?->archived_at !== null) {
                throw new InvalidArgumentException('This strategy is archived. Restore it first.');
            }
            $f();
        } catch (InvalidArgumentException $e) {
            $this->addError('draft', $e->getMessage());

            return false;
        }
        $this->done = $done;

        return true;
    }

    /** Each rule line with its IR path, its video time and whether the AI made a choice in it (amber on the page). */
    private function keyed(array $lines, LabRuleDraft $draft): array
    {
        $n = ['setup' => 0, 'manage' => 0, 'exit' => 0];
        $at = array_map(fn ($c) => (string) $c['at'], $draft->choices ?? []);

        return array_map(function ($l) use (&$n, $at, $draft) {
            $key = isset($n[$l['part']]) ? $l['part'].'['.($n[$l['part']]++).']' : $l['part'];
            $guess = false;
            foreach ($at as $a) {
                $top = $key === 'market' && ! preg_match('/^(setup|entry|stop|target|manage|exit)\b/', $a);
                $guess = $guess || $top || $a === $key || str_starts_with($a, $key.'.');
            }

            return $l + ['key' => $key, 'mark' => $draft->marks[$key] ?? null, 'guess' => $guess];
        }, $lines);
    }

    private function current(): ?LabRuleDraft
    {
        return $this->draftId ? LabRuleDraft::find($this->draftId) : null;
    }

    public function setStatus(int $id, string $status, LabEngagementRepository $lab, LabSnapshotRepository $snapshots): void
    {
        $to = LabRequestStatus::tryFrom($status) ?? abort(422);
        $key = null;
        if ($to === LabRequestStatus::Tested) {
            $keys = array_map(fn ($s) => $s->key(), $snapshots->strategies());
            $key = $this->link[$id] ?? '';
            if (! in_array($key, $keys, true)) {
                $this->addError('link.'.$id, 'Pick the published strategy page this request became.');

                return;
            }
        }
        $lab->setRequestStatus($id, $to, $key);
        $this->done = 'Request #'.$id.': '.$to->label().'.';
    }

    public function render(LabEngagementRepository $lab, LabSnapshotRepository $snapshots, IrRenderer $renderer, RuleDraftList $list, RetireRuleDraft $retire, VersionScreen $versions)
    {
        $draft = $this->current();
        $this->draftId = $draft?->id;

        $asked = $this->asking ? LabRuleDraft::with('version')->find($this->asking[0]) : null;

        return view('livewire.admin.lab-requests', ($draft ? $this->draftScreen($draft, $renderer, $versions) : $this->listScreen($lab, $snapshots, $list))
            + ['question' => $asked ? $retire->preview($asked) + ['id' => $asked->id, 'kind' => $this->asking[1]] : null]);
    }

    /** The list's own filters, carried by every link so that "All strategies" comes back to the same list. */
    private function filters(): array
    {
        return array_filter(['status' => $this->status, 'q' => $this->search, 'market' => $this->market, 'sort' => $this->sort === 'date' ? '' : $this->sort]);
    }

    private function listScreen(LabEngagementRepository $lab, LabSnapshotRepository $snapshots, RuleDraftList $list): array
    {
        $public = (bool) config('public_lab.site_only');
        $tab = in_array($this->view, ['strategies', 'requests'], true) && ! $public ? $this->view : ($public ? 'requests' : 'strategies');
        $all = $public ? collect() : $list->rows();
        $found = RuleDraftList::filter($all, $this->search, $this->market);
        $inList = $found->where('group', '!=', 'arch');
        // in its own order the list opens with the latest work; what waits for the owner is folded at the end, with its count
        $folds = $this->status === '' && $this->sort === 'date';
        $rows = RuleDraftList::sort(match (true) {
            $folds => $inList->where('group', '!=', 'need'), $this->status === '' => $inList, default => $found->where('group', $this->status)
        }, $this->sort);
        $page = $rows->take($this->shown);
        $needs = $folds ? RuleDraftList::sort($inList->where('group', 'need'), 'date') : collect();
        $requests = $lab->allRequests();

        return [
            'draft' => null,
            'tab' => $tab,
            'public' => $public,
            'total' => $all->where('group', '!=', 'arch')->count(),
            'none' => $all->isEmpty(),
            'counts' => ['' => $inList->count()] + collect(RuleDraftList::GROUPS)->map(fn ($l, $g) => $found->where('group', $g)->count())->all(),
            'rows' => $page,
            'needs' => $needs,
            'folds' => $folds,
            'lines' => $page->filter(fn ($r) => $r['run_id'] !== null)->mapWithKeys(fn ($r) => [$r['id'] => RuleDraftList::line($r['run_id'])])->all(),
            'papers' => $this->status === 'paper' ? StrategyTestRun::with('version')->whereIn('id', $page->pluck('paper_run')->filter())->get()->mapWithKeys(fn ($r) => [$r->id => StageTrades::compare($r)])->all() : [],
            'matching' => $rows->count(),
            'marketNames' => $all->where('market_id', '!=', '')->pluck('market', 'market_id')->sort()->all(),
            'filters' => $this->filters(),
            'busy' => $all->contains('group', 'run'),
            'requests' => $requests,
            'requestDrafts' => $public ? [] : LabRuleDraft::query()->whereIn('request_id', $requests->pluck('id'))->orderBy('id')->pluck('id', 'request_id')->all(),
            'strategies' => collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s->name.' · '.$s->marketLabel()])->sort()->all(),
        ];
    }

    private function draftScreen(LabRuleDraft $draft, IrRenderer $renderer, VersionScreen $versions): array
    {
        $version = $draft->status === LabDraftStatus::Approved ? $draft->version : null;
        $runs = $version ? StrategyTestRun::with('requester', 'version')->where('strategy_version_id', $version->id)->latest('id')->limit(20)->get() : collect();
        $official = $runs->first(fn ($r) => $r->isOfficial() && $r->status === TestRunStatus::Done);
        $stages = $version ? StrategyStageChange::with('decider')->where('strategy_version_id', $version->id)->orderBy('id')->get() : collect();
        $paper = $runs->filter(fn ($r) => $r->isOfficial() && $r->status === TestRunStatus::Done)->unique('market')
            ->map(fn ($r) => ['market' => $r->market, 'backtest' => $r->result, 'stage' => $stages->where('market', $r->market)->last()?->stage,
                'record' => PaperRecord::read($version->id, $r->market), 'seconds' => PaperRecord::seconds($version->id, $r->market)])->values()->all();
        $onPaper = collect($paper)->contains(fn ($p) => $p['stage'] === StrategyStage::Paper);
        $market = (string) ($draft->ir['market'] ?? '');
        $own = $runs->first(fn ($r) => $r->isOfficial() && $r->status === TestRunStatus::Done && $r->market === $market);
        $this->shownStage = $own && in_array($this->shownStage, [StageTrades::PAPER, StageTrades::LIVE], true) ? $this->shownStage : 'backtest';
        $set = $this->shownStage === 'backtest' ? null : StageTrades::of($this->shownStage, $version, $market);
        $busy = $runs->contains(fn ($r) => in_array($r->status, [TestRunStatus::Queued, TestRunStatus::Running], true));

        return [
            'draft' => $draft,
            'family' => $version ? $versions->of($draft) : null,
            'filters' => $this->filters(),
            'marketName' => RuleDraftList::marketName($market),
            'runNumbers' => $numbers = $runs->filter(fn ($r) => $r->status === TestRunStatus::Done)->mapWithKeys(fn ($r) => [$r->id => RuleDraftList::result($r, $version->ir)])->all(),
            'paperGoal' => LiveGate::get()['min_paper_trades'],
            'numbers' => $own ? RuleDraftList::result($own, $draft->ir) : null,
            'examHidden' => $own ? (TestRunTrades::masked($own, $own->result ?? [])['exam_hidden'] ?? null) : null,  // split-guard-1
            'tradeReport' => $own ? \App\Domain\Strategy\Support\TradeReport::of($own) : null,  // phase 1 trade report, learning days only
            'examAfter' => $version ? \App\Domain\PublicLab\Support\ExamWindow::madeAfter($version) : null,  // split-rule-1
            'set' => $set,
            'setNumbers' => $set && $set['rows'] ? BacktestNumbers::forRule($set['rows'], $set, $draft->ir, $market, $set['inr']) : null,
            'canBacktest' => $version && ! $own && ! $busy && isset(QueueTestRun::MARKETS[$market]),
            'exam' => $exam = $version ? app(ExamDays::class)->of($draft) : null,
            'examLists' => collect($exam['runs'] ?? [])->mapWithKeys(fn ($r) => [$r->id => TestRunTrades::rows($r)])->all(),
            'better' => match (true) {
                ! $version || $draft->archived_at !== null => null,
                (bool) ($found = SearchDesk::latest($draft))?->status->isOpen() => 'Search running',
                SearchDesk::test($draft) !== null => 'Find a better version',
                default => $found?->status === SearchStatus::Done ? 'Last search' : null,
            },
            'canPaper' => $own && $stages->where('market', $market)->last()?->stage === null ? $market : null,
            'lines' => $draft->errors === [] && is_array($draft->ir) ? $this->keyed($renderer->lines($draft->ir), $draft) : [],
            'version' => $version,
            'runs' => $runs,
            'official' => $official,
            'own' => $own,
            'stage' => $version ? ($onPaper ? 4 : ($official ? 3 : 2)) : 1,
            'paper' => $paper,
            'tradeLists' => $runs->mapWithKeys(fn ($r) => [$r->id => TestRunTrades::rows($r)])->all(),
            'history' => $this->history($draft, $runs, $stages, $numbers),
            'markets' => QueueTestRun::MARKETS,
            'periods' => QueueTestRun::PERIODS,
        ];
    }

    /** Every decision on this strategy, newest first: who and when (mockup 115 "History"). */
    private function history(LabRuleDraft $draft, $runs, $stages, array $numbers): array
    {
        $out = [$draft->model === SaveBuiltRule::MODEL ? ['at' => $draft->created_at, 'who' => 'Owner', 'what' => 'Built in the builder']
            : ['at' => $draft->created_at, 'who' => 'AI', 'what' => 'Draft from '.($draft->source_url ? 'the video' : 'the request')]];
        if ($draft->decided_at || $draft->status === LabDraftStatus::NeedsPerson) {
            $out[] = ['at' => $draft->decided_at ?? $draft->updated_at, 'who' => $draft->decided_by ? (User::find($draft->decided_by)?->name ?? 'Owner') : 'Telegram',
                'what' => match ($draft->status) {
                    LabDraftStatus::Approved => 'Approved version '.($draft->version?->version_number ?? ''),
                    LabDraftStatus::Rejected => 'Not testable as written',
                    default => 'Needs a person',
                }];
        }
        foreach ($runs as $r) {
            $out[] = ['at' => $r->created_at, 'who' => $r->requester?->name ?? 'Owner',
                'what' => 'Backtest, '.RuleDraftList::marketName($r->market).', '.($r->isOfficial() ? 'all our data' : ($r->period === 'custom' ? 'custom dates' : $r->period))
                    .match ($r->status) {
                        TestRunStatus::Done => ' → '.RuleDraftList::money($numbers[$r->id]['net'], $numbers[$r->id]['unit']).' on '.$numbers[$r->id]['trades'].' trades', TestRunStatus::Failed => ' → failed', default => ''
                    }];
        }
        foreach ($stages as $c) {
            $out[] = ['at' => $c->created_at, 'who' => $c->decider?->name ?? 'Owner',
                'what' => ($c->stage === StrategyStage::Paper ? 'Start paper trading, ' : 'Pause paper trading, ').(QueueTestRun::MARKETS[$c->market][0] ?? $c->market).($c->note ? ' ('.$c->note.')' : '')];
        }
        usort($out, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $out;
    }
}
