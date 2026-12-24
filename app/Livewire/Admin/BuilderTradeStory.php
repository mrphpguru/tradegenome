<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\StrategyCompiler\Blocks\IrRenderer;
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
                $this->show($got['story']);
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
        $ir = StrategyVersion::query()->find($this->version)?->ir ?? [];
        $r = app(IrRenderer::class);
        $out = [];
        foreach ($ir['setup'] ?? [] as $st) {
            if (isset($st['id']) && ($plain = $r->plainStart($st)) !== null) {
                $out[(string) $st['id']] = 'Start the trade when '.$plain;
            }
        }

        return $out;
    }

    private function show(array $r): void
    {
        $this->state = 'shown';
        $this->job = null;
        $this->dispatch('builder-preview', examples: [['story' => $r['story'], 'bars' => $r['bars'], 'tf_ms' => $r['tf_ms'] ?? null]], reason: '');
    }

    private function fail(string $why): void
    {
        $this->state = 'failed';
        $this->job = null;
        $this->note = $why;
        $this->dispatch('builder-preview', examples: [], reason: $why);
    }

    public function render()
    {
        $v = StrategyVersion::query()->with('strategy')->find($this->version);

        return view('livewire.admin.builder-trade-story', [
            'name' => (string) ($v?->ir['name'] ?? $v?->strategy?->name ?? 'Rule'),
            'when' => Carbon::createFromTimestampMs($this->conf)->setTimezone('Asia/Kolkata')->format('j M Y, H:i').' IST',
        ])->title('Trade story · '.($v?->ir['name'] ?? 'Rule'));
    }
}
