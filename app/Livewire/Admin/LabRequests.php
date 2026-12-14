<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Enums\LabRequestStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Repositories\Contracts\LabEngagementRepository;
use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use App\Domain\Strategy\Actions\ChangeStrategyStage;
use App\Domain\Strategy\Actions\QueueTestRun;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\Strategy\Support\ViewerLink;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use InvalidArgumentException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The owner's test-request queue (doc 111 §10.14, owner 13 Dec 2026): move a request along and, once tested, point it
 * at the published strategy page so that page says "tested because N of you asked". Rule drafts (SB-3, mockup 114): the
 * AI's reading of a requested video as rule blocks, which the owner approves, changes or declines here or on Telegram.
 * Once approved, the same card is the strategy's control panel (mockup 115): stage bar, Test now with a period, the
 * test runs and their result, and the history of every decision.
 */
#[Layout('components.app-layout')]
class LabRequests extends Component
{
    /** @var array<int, string> request id => strategy key chosen in the row */
    public array $link = [];

    public ?string $done = null;

    #[Url(as: 'draft')]
    public ?int $draftId = null;

    public bool $editing = false;

    public string $irJson = '';

    public string $note = '';

    public string $testMarket = '';

    public string $testPeriod = 'all';

    public string $testFrom = '';

    public string $testTo = '';

    public function testNow(QueueTestRun $queue): void
    {
        $version = $this->current()?->version ?? abort(404);
        $market = $this->testMarket ?: ($version->ir['market'] ?? '');
        $this->run(fn () => $queue($version, $market, $this->testPeriod, auth()->user(), $this->testFrom ?: null, $this->testTo ?: null),
            'Test queued: '.(QueueTestRun::MARKETS[$market][0] ?? $market).', '.lcfirst(QueueTestRun::PERIODS[$this->testPeriod] ?? '').'. The T40 picks it up within a minute or two.');
    }

    public function openDraft(int $id): void
    {
        $this->draftId = $id;
        $this->editing = false;
        $this->testMarket = '';
        $this->testPeriod = 'all';
        $this->resetErrorBag();
    }

    public function pick(int $choice, int $option, DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $c = $draft->choices[$choice] ?? abort(422);
        $this->run(fn () => $decide->change($draft, $c['at'], $c['options'][$option] ?? abort(422)), 'Changed: '.$c['question']);
    }

    public function edit(): void
    {
        $draft = $this->current() ?? abort(404);
        $this->irJson = json_encode($draft->ir, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->editing = true;
    }

    public function saveEdit(DecideRuleDraft $decide): void
    {
        $draft = $this->current() ?? abort(404);
        $ir = json_decode($this->irJson, true);
        if (! is_array($ir)) {
            $this->addError('irJson', 'That is not valid JSON.');

            return;
        }
        if ($this->run(fn () => $decide->replace($draft, $ir), 'Blocks saved and checked.')) {
            $this->editing = false;
        }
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

    private function run(callable $f, string $done): bool
    {
        try {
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

    public function render(LabEngagementRepository $lab, LabSnapshotRepository $snapshots, IrRenderer $renderer)
    {
        $drafts = LabRuleDraft::query()->latest('id')->limit(30)->get();
        $draft = $this->current() ?? $drafts->first(fn ($d) => in_array($d->status, [LabDraftStatus::Pending, LabDraftStatus::NeedsPerson], true));
        $this->draftId = $draft?->id;
        $version = $draft?->status === LabDraftStatus::Approved ? $draft->version : null;
        $runs = $version ? StrategyTestRun::with('requester')->where('strategy_version_id', $version->id)->latest('id')->limit(20)->get() : collect();
        $official = $runs->first(fn ($r) => $r->isOfficial() && $r->status === TestRunStatus::Done);
        $stages = $version ? StrategyStageChange::with('decider')->where('strategy_version_id', $version->id)->orderBy('id')->get() : collect();
        $paper = $runs->filter(fn ($r) => $r->isOfficial() && $r->status === TestRunStatus::Done)->unique('market')
            ->map(fn ($r) => ['market' => $r->market, 'backtest' => $r->result, 'stage' => $stages->where('market', $r->market)->last()?->stage,
                'record' => PaperRecord::read($version->id, $r->market)])->values()->all();
        $onPaper = collect($paper)->contains(fn ($p) => $p['stage'] === StrategyStage::Paper);

        return view('livewire.admin.lab-requests', [
            'drafts' => $drafts,
            'draft' => $draft,
            'lines' => $draft && $draft->errors === [] && is_array($draft->ir) ? $this->keyed($renderer->lines($draft->ir), $draft) : [],
            'version' => $version,
            'runs' => $runs,
            'official' => $official,
            'stage' => ! $draft ? 0 : ($version ? ($onPaper ? 4 : ($official ? 3 : 2)) : 1),
            'paper' => $paper,
            'tradeLists' => $runs->mapWithKeys(fn ($r) => [$r->id => $this->tradeList($r)])->all(),
            'history' => $draft ? $this->history($draft, $runs, $stages) : [],
            'markets' => QueueTestRun::MARKETS,
            'periods' => QueueTestRun::PERIODS,
            'requests' => $lab->allRequests(),
            'strategies' => collect($snapshots->strategies())->mapWithKeys(fn ($s) => [$s->key() => $s->name.' · '.$s->marketLabel()])->sort()->all(),
        ]);
    }

    /** Every decision on this strategy, newest first: who and when (mockup 115 "History"). */
    private function history(LabRuleDraft $draft, $runs, $stages): array
    {
        $out = [['at' => $draft->created_at, 'who' => 'AI', 'what' => 'Draft from '.($draft->source_url ? 'the video' : 'the request')]];
        if ($draft->decided_at || $draft->status === LabDraftStatus::NeedsPerson) {
            $out[] = ['at' => $draft->decided_at ?? $draft->updated_at, 'who' => $draft->decided_by ? (\App\Models\User::find($draft->decided_by)?->name ?? 'Owner') : 'Telegram',
                'what' => match ($draft->status) {
                    LabDraftStatus::Approved => 'Approved version '.($draft->version?->version_number ?? ''),
                    LabDraftStatus::Rejected => 'Not testable as written',
                    default => 'Needs a person',
                }];
        }
        foreach ($runs as $r) {
            $out[] = ['at' => $r->created_at, 'who' => $r->requester?->name ?? 'Owner',
                'what' => 'Test now, '.(QueueTestRun::MARKETS[$r->market][0] ?? $r->market).', '.($r->isOfficial() ? 'all data' : ($r->period === 'custom' ? 'custom dates' : $r->period.' explore'))
                    .match ($r->status) { TestRunStatus::Done => ' → '.str_replace('-', '−', number_format((float) ($r->result['net_r'] ?? 0), 1)).' R on '.($r->result['trades'] ?? 0).' trades', TestRunStatus::Failed => ' → failed', default => '' }];
        }
        foreach ($stages as $c) {
            $out[] = ['at' => $c->created_at, 'who' => $c->decider?->name ?? 'Owner',
                'what' => ($c->stage === StrategyStage::Paper ? 'Start paper trading, ' : 'Pause paper trading, ').(QueueTestRun::MARKETS[$c->market][0] ?? $c->market).($c->note ? ' ('.$c->note.')' : '')];
        }
        usort($out, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $out;
    }

    /** A run's trades (result trade_list, else Sentinel's full result file run-<id>.json) for the "each trade" drawer, with each trade's Story link (SB-3 §4c). */
    private function tradeList(StrategyTestRun $run): array
    {
        $ends = ['target' => 'Target', 'stop' => 'Stop', 'time' => 'Time exit', 'session_end' => 'Time exit', 'eod' => 'Day end'];

        $list = $run->result['trade_list'] ?? null;
        if (! is_array($list) && $run->status === TestRunStatus::Done) {
            $file = storage_path('bot-sentinel/strategy-test-runs/run-'.$run->id.'.json');
            $list = is_file($file) ? (json_decode((string) file_get_contents($file), true)['trade_list'] ?? null) : null;
        }

        return collect(is_array($list) ? $list : [])->filter(fn ($t) => is_array($t) && isset($t['entry_ms'], $t['r']))
            ->sortBy('entry_ms')->values()->map(fn ($t) => [
                'when' => \Carbon\CarbonImmutable::createFromTimestampMs((int) $t['entry_ms'])->timezone('Asia/Kolkata')->format('j M, g:i A'),
                'side' => ucfirst((string) ($t['side'] ?? '')),
                'entry' => $t['entry'] ?? '—',
                'stop' => $t['stop'] ?? '—',
                'exit' => $t['exit'] ?? '—',
                'ended' => $ends[$t['exit_kind'] ?? ''] ?? ucfirst(str_replace('_', ' ', (string) ($t['exit_kind'] ?? ''))),
                'r' => (float) $t['r'],
                'story' => isset($t['conf_ms']) ? ViewerLink::for($run->market, http_build_query(['mode' => 'replay',
                    'date' => gmdate('Y-m-d', intdiv((int) $t['entry_ms'], 1000)), 'story' => 'irpaper|v'.$run->strategy_version_id.'|'.(int) $t['conf_ms']])) : null,
            ])->all();
    }
}
