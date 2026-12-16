<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The strategy builder's chart (SB-3 §4f, owner 16 Dec 2026: "visualise the strategy in the chart while building it"):
 * about 1.5 s after the rule changes, Sentinel's builder job runs it over the last 30 days and up to three examples are
 * drawn by the lab's Story host (resources/js/lab-story.js). Its own component, so its waiting never redraws the form.
 */
class BuilderChart extends Component
{
    private const WAIT_S = 1.5;

    public array $ir = [];

    public ?string $hash = null;

    public float $due = 0;

    public ?string $job = null;

    public ?string $jobFor = null;

    public float $asked = 0;

    /** What the card says: setups, wins, net R, the examples' labels, or the step no day passed. */
    public array $preview = [];

    public string $note = '';

    public function mount(array $ir): void
    {
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $this->rule($ir);
    }

    #[On('builder-rule')]
    public function rule(array $ir): void
    {
        $this->ir = $ir;
        $hash = md5((string) json_encode($ir));
        if ($hash !== $this->hash) {
            $this->hash = $hash;
            $this->due = microtime(true) + self::WAIT_S;
        }
    }

    public function tick(BuilderJobs $jobs, IrValidator $validator): void
    {
        if ($this->job !== null) {
            $r = $jobs->result($this->job);
            if ($r === null) {
                if (microtime(true) - $this->asked > 60) {
                    $this->job = null;
                    $this->note = 'The chart is not answering (Sentinel\'s builder job).';
                }

                return;
            }
            $this->job = null;
            if ($this->jobFor === $this->hash && ! ($r['superseded'] ?? false)) {
                $this->show($r);
            } elseif ($this->due <= 0) {
                $this->due = microtime(true);
            }
        }
        if ($this->due <= 0 || microtime(true) < $this->due) {
            return;
        }
        $this->due = 0;
        $n = count($validator->validate($this->ir));
        if (($this->ir['setup'] ?? []) === [] || $n > 0) {
            $this->preview = [];
            $this->note = ($this->ir['setup'] ?? []) === [] ? 'Add a step and the chart draws the rule here.'
                : 'Fix the '.($n === 1 ? 'red check' : "{$n} red checks").' in “What the rule does” (tap one, or “Fix it for me”), then the chart draws this rule.';
            $this->dispatch('builder-preview', examples: [], reason: $this->note);

            return;
        }
        $this->job = $jobs->preview($this->ir, (int) auth()->id());
        $this->jobFor = $this->hash;
        $this->asked = microtime(true);
        $this->note = $this->job ? '' : 'Sentinel can\'t be reached right now.';
    }

    private function show(array $r): void
    {
        if (! ($r['ok'] ?? false)) {
            $this->preview = [];
            $this->note = (string) ($r['why'] ?? 'No answer.');
            $this->dispatch('builder-preview', examples: [], reason: $this->note);

            return;
        }
        $examples = $r['examples'] ?? [];
        $tz = 'Asia/Kolkata';  // the chart's clock (Sentinel's Story view shows IST)
        $this->preview = [
            'setups' => (int) ($r['setups'] ?? 0), 'wins' => (int) ($r['wins'] ?? 0), 'net_r' => (float) ($r['net_r'] ?? 0),
            'days' => (int) ($r['days'] ?? 30), 'stuck_at' => $r['stuck_at'] ?? null,
            'examples' => array_map(fn ($e) => ['win' => ($e['r'] ?? 0) > 0, 'r' => round((float) ($e['r'] ?? 0), 2),
                'at' => isset($e['entry_ms']) ? Carbon::createFromTimestampMs((int) $e['entry_ms'])->setTimezone($tz)->format('j M H:i').' IST' : ''], $examples),
        ];
        $this->note = '';
        $reason = match (true) {
            $examples !== [] => '',
            (int) ($r['setups'] ?? 0) > 0 => 'Found '.$r['setups'].' setups, but none could be drawn. Tell me and I\'ll look.',
            default => 'No setup in '.($r['days'] ?? 30).' days: no day got past step '.((int) ($r['stuck_at'] ?? 0) + 1).'.',
        };
        $this->dispatch('builder-preview', examples: $examples, reason: $reason);
    }

    public function render()
    {
        return view('livewire.admin.builder-chart');
    }
}
