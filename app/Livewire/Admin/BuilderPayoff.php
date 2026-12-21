<?php

namespace App\Livewire\Admin;

use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\StrategyCompiler\Blocks\OptionCatalog;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The builder's option cockpit (multi-leg plan M2, mockup 119; owner 20 Dec 2026 "Opstra-style user friendliness"):
 * about a second after the legs change, Sentinel's builder job prices them on the newest stored chain (strikes,
 * premiums, estimated volatility, the chain around ATM, charges). The page draws the payoff, the what-if sliders and
 * the Greeks with resources/js/option-payoff.js; Laravel never prices an option (SC-1 R19). Its own component, so its
 * waiting never redraws the form.
 */
class BuilderPayoff extends Component
{
    private const WAIT_S = 1.0;

    public ?array $position = null;

    public ?string $market = null;

    public ?string $hash = null;

    public float $due = 0;

    public ?string $job = null;

    public ?string $jobFor = null;

    public float $asked = 0;

    public string $note = '';

    /** Step 5 (owner 21 Dec 2026): only the Trade numbers, no chart, tabs or sliders. */
    public bool $compact = false;

    public function mount(array $ir, bool $compact = false): void
    {
        $this->compact = $compact;
        abort_unless(auth()->user()?->isSuperAdmin() === true, 403);
        $this->rule($ir);
    }

    #[On('builder-rule')]
    public function rule(array $ir): void
    {
        $this->position = $ir['position'] ?? null;
        $this->market = $ir['market'] ?? null;
        $hash = md5((string) json_encode([$this->market, $this->position['legs'] ?? null, $this->position['underlying'] ?? null]));
        if ($hash !== $this->hash) {
            $this->hash = $hash;
            $this->due = microtime(true) + self::WAIT_S;
        }
    }

    public function tick(BuilderJobs $jobs): void
    {
        if ($this->job !== null) {
            $r = $jobs->result($this->job);
            if ($r === null) {
                if (microtime(true) - $this->asked > 60) {
                    $this->job = null;
                    $this->note = 'The option prices are not answering (Sentinel\'s builder job).';
                }

                return;
            }
            $this->job = null;
            if ($this->jobFor === $this->hash && ! ($r['superseded'] ?? false)) {
                $this->note = ($r['ok'] ?? false) ? '' : (string) ($r['why'] ?? 'No answer.');
                $this->dispatch('builder-legs', legs: ($r['ok'] ?? false) ? $r : null);
            } elseif ($this->due <= 0) {
                $this->due = microtime(true);
            }
        }
        if ($this->due <= 0 || microtime(true) < $this->due) {
            return;
        }
        $this->due = 0;
        $errors = OptionCatalog::errors($this->position, $this->market);
        if (OptionCatalog::tradesChart($this->position) || $errors !== []) {
            $this->note = $errors === [] ? '' : 'Fix the legs first: '.$errors[0].'.';
            $this->dispatch('builder-legs', legs: null);

            return;
        }
        $this->job = $jobs->legs(['market' => $this->market, 'position' => $this->position], (int) auth()->id());
        $this->jobFor = $this->hash;
        $this->asked = microtime(true);
        $this->note = $this->job ? '' : 'Sentinel can\'t be reached right now.';
    }

    public function render()
    {
        return view('livewire.admin.builder-payoff');
    }
}
