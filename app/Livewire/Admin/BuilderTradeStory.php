<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Strategy\Support\TestRunTrades;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
use App\Domain\StrategyCompiler\Blocks\OpenFor;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One tested or paper trade of a builder rule, told by its Story (owner 24 Dec 2026: the rule's own indicators in each
 * trade story). Sentinel's builder job makes it from the stored candles (speed rule: never inside a chart viewer), ahead
 * of any preview waiting in its queue; a story made before opens at once. Drawn by the lab's Story host.
 */
#[Layout('components.app-layout')]
class BuilderTradeStory extends Component
{
    public int $version;

    public int $conf;

    #[Url]
    public string $market = '';

    /** The test run the story was opened from: "Trade 12 of 55" with the previous / next trade (mockup 121). */
    #[Url]
    public int $run = 0;

    /** The chart's contract (MCX: "CRUDEOIL Oct future"), from the builder job. */
    public string $contract = '';

    public ?string $job = null;

    public float $asked = 0;

    public string $state = 'asking';

    public string $note = '';

    public function mount(int $version, int $conf): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $this->version = $version;
        $this->conf = $conf;
        abort_unless(StrategyVersion::query()->whereKey($version)->exists(), 404);
    }

    public function tick(BuilderJobs $jobs): void
    {
        if ($this->state !== 'asking' && $this->state !== 'making') {
            return;
        }
        if ($this->job === null) {
            $got = $jobs->story($this->version, $this->conf, $this->market !== '' ? $this->market : null, (int) auth()->id(), $this->words());
            if ($got === null) {
                $this->fail('Sentinel can\'t be reached right now. Try again in a minute.');
            } elseif (isset($got['story'])) {
                ($got['story']['ok'] ?? false) ? $this->show($got['story']) : $this->fail((string) ($got['story']['why'] ?? 'No answer.'));
            } else {
                $this->job = $got['job'];
                $this->asked = microtime(true);
                $this->state = 'making';
            }

            return;
        }
        $r = $jobs->result($this->job);
        if ($r === null) {
            if (microtime(true) - $this->asked > 90) {
                $this->fail('The story is taking too long (Sentinel\'s builder job). Try again in a minute.');
            }

            return;
        }
        ($r['ok'] ?? false) ? $this->show($r) : $this->fail((string) ($r['why'] ?? 'No answer.'));
    }

    /** @return array<string, string> setup step id => "Start the trade when …", the builder's own sentence for each start */
    private function words(): array
    {
        return app(IrRenderer::class)->startWords(StrategyVersion::query()->find($this->version)?->ir ?? []);
    }

    private function show(array $r): void
    {
        $this->state = 'shown';
        $this->job = null;
        $this->contract = (string) ($r['contract'] ?? '');
        $this->dispatch('builder-preview', examples: [['story' => $r['story'], 'bars' => $r['bars'], 'tf_ms' => $r['tf_ms'] ?? null]], reason: '');
    }

    private function fail(string $why): void
    {
        $this->state = 'failed';
        $this->job = null;
        $this->note = $why;
        $this->dispatch('builder-preview', examples: [], reason: $why);
    }

    /** @return array{i: int, n: int, prev: ?string, next: ?string, what: string, trade: array}|null */
    private function nav(): ?array
    {
        if ($this->run <= 0) {
            return null;
        }
        $run = StrategyTestRun::withChanges()->with('version')->whereKey($this->run)->where('strategy_version_id', $this->version)->first();
        if ($run === null) {
            return null;
        }
        $rows = TestRunTrades::rows($run);
        $paths = collect($rows)->pluck('story.path')->values()->all();
        $i = collect($paths)->search(fn ($p) => is_string($p) && str_contains($p, '/'.$this->conf.'?'));
        if ($i === false) {
            return null;
        }

        return ['i' => $i + 1, 'n' => count($paths), 'prev' => $paths[$i - 1] ?? null, 'next' => $paths[$i + 1] ?? null,
            'what' => $run->kind === StrategyTestRun::EXAM ? 'Exam days' : 'Backtest', 'trade' => $rows[$i]];
    }

    /** The trade's result in its unit after charges (R, or rupees for option legs), for the page's first line. */
    private function result(array $t): ?array
    {
        $v = $t['inr'] ?? $t['r'];
        if ($v === null) {
            return null;
        }
        $sign = $v > 0 ? '+' : ($v < 0 ? '−' : '');

        return ['what' => trim($t['side'].', '.(['Stop' => 'SL hit', 'Target' => 'TP hit'][$t['ended']] ?? mb_strtolower($t['ended'])), ', '), 'tone' => $v > 0 ? 'up' : ($v < 0 ? 'dn' : ''),
            'value' => $t['inr'] !== null ? $sign.'₹'.number_format(abs($v)) : $sign.number_format(abs($v), 2).'R'];
    }

    /** What the charges did to a chart rule's trade, said when they took a tenth of the risk or more. */
    private function charges(array $t): ?string
    {
        if ($t['net_pts'] === null || ! is_numeric($t['entry']) || ! is_numeric($t['stop']) || ! is_numeric($t['exit'])) {
            return null;
        }
        $risk = abs((float) $t['entry'] - (float) $t['stop']);
        $fee = ((float) $t['exit'] - (float) $t['entry']) * ($t['dir'] === 'short' ? -1 : 1) - (float) $t['net_pts'];
        if ($risk <= 0 || $fee / $risk < 0.1) {
            return null;
        }
        $dp = strlen(rtrim(substr((string) strrchr((string) $t['entry'], '.'), 1), '0')) > 2 ? 3 : 2;

        return 'Charges took '.number_format($fee / $risk, 2).'R: the SL was only '.number_format($risk, $dp).' points from the entry, so they weigh more.';
    }

    public function render()
    {
        $v = StrategyVersion::query()->with('strategy')->find($this->version);

        $draft = LabRuleDraft::query()->where('strategy_version_id', $this->version)->latest('id')->value('id');

        $nav = $this->nav();

        return view('livewire.admin.builder-trade-story', [
            'nav' => $nav,
            'result' => $nav !== null ? $this->result($nav['trade']) : null,
            'charges' => $nav !== null ? $this->charges($nav['trade']) : null,
            // the rule's own builder page, never url()->previous() (a story opened in a new tab or by ‹ › pointed at itself)
            'back' => $draft !== null ? route('system.strategy-builder', ['draft' => $draft]) : route('system.strategy-builder'),
            'long' => OpenFor::long($v?->ir ?? []),  // weeks of option prices to read: up to half a minute the first time
            'name' => (string) ($v?->ir['name'] ?? $v?->strategy?->name ?? 'Rule'),
            'day' => Carbon::createFromTimestampMs($this->conf)->setTimezone('Asia/Kolkata')->format('j M, H:i').' IST',
            'when' => Carbon::createFromTimestampMs($this->conf)->setTimezone('Asia/Kolkata')->format('j M Y, H:i').' IST',
        ])->title('Trade story · '.($v?->ir['name'] ?? 'Rule'));
    }
}
