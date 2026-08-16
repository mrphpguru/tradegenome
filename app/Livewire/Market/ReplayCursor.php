<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Chart\Query\ChartReadModel;
use App\Domain\MarketData\Time\ContextConductor;
use App\Domain\MarketData\Time\Exceptions\CalendarCoverageException;
use App\Domain\MarketData\Time\Exceptions\StaleContextVersion;
use App\Domain\MarketData\Time\MarketContextBinding;
use App\Domain\MarketData\Time\Models\MarketContext;
use App\Domain\MarketData\Time\StepInterval;
use App\Http\Middleware\EstablishMarketContext;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The replay cursor control — the first user-visible proof of the Market Time layer.
 *
 * Deliberately plain. It exists to demonstrate that one cursor drives every read, not to be the
 * replay product: no scrubber, no playback, no styling ambition. Those belong to the surface that
 * gets designed once the foundation is trusted.
 *
 * Context survival is the whole trick, and it rests on two mechanisms rather than one:
 *
 *   #[Url]     puts the context id in the query string, so a browser REFRESH restores it.
 *   booted()   re-binds on EVERY Livewire round-trip. Livewire updates POST to /livewire/update
 *              with no page query string, so without this a wire:click or wire:poll would arrive
 *              with no context bound and the request would fall back to LIVE — silently showing
 *              today's market inside what still looked like a replay.
 *
 * The session pointer is written too, so plain (non-Livewire) requests in the same tab stay on the
 * same cursor via EstablishMarketContext.
 */
class ReplayCursor extends Component
{
    #[Url(as: 'context', except: null)]
    public ?int $contextId = null;

    public string $symbol = 'NIFTY';

    public string $timeframe = 'm1';

    /** Form state for creating a context: IST wall-clock, because that is how a trader thinks. */
    public string $date = '2026-08-13';

    public string $time = '10:00';

    public string $universe = 'NSE_FO';

    public ?string $error = null;

    /**
     * Runs on mount AND on every subsequent Livewire request, which is what keeps a replay a
     * replay across interactions.
     */
    public function booted(MarketContextBinding $binding, ContextConductor $conductor): void
    {
        if ($this->contextId === null) {
            return;
        }

        try {
            $conductor->bind($this->contextId);
        } catch (\Throwable) {
            // The context no longer exists. Drop the pointer rather than leaving the component
            // claiming a cursor it cannot honour — the UI then shows the LIVE state truthfully.
            $this->contextId = null;
            session()->forget(EstablishMarketContext::SESSION_KEY);
        }
    }

    public function createContext(ContextConductor $conductor): void
    {
        $this->error = null;

        try {
            // The trader picks IST; the cursor is stored UTC. Converting here, once, is what keeps
            // "one global UTC cursor" true while still letting the input be local wall-clock.
            $cursor = CarbonImmutable::parse("{$this->date} {$this->time}", 'Asia/Kolkata')->utc();
        } catch (\Throwable $e) {
            $this->error = 'Could not read that date/time: '.$e->getMessage();

            return;
        }

        $context = $conductor->createReplay($cursor, $this->universe);

        $this->contextId = $context->id;
        session()->put(EstablishMarketContext::SESSION_KEY, $context->id);
    }

    public function stepMinutes(int $steps, ContextConductor $conductor): void
    {
        $this->move($conductor, StepInterval::Minute, $steps);
    }

    public function stepDays(int $steps, ContextConductor $conductor): void
    {
        $this->move($conductor, StepInterval::Day, $steps);
    }

    /** Polled refresh — proves wire:poll does not silently revert the cursor to LIVE. */
    public function tick(): void
    {
        // Intentionally empty: booted() has already re-bound the context, and re-rendering is the
        // whole assertion. A poll that quietly dropped the context would show live data here.
    }

    private function move(ContextConductor $conductor, StepInterval $interval, int $steps): void
    {
        $this->error = null;
        $context = $this->context();

        if ($context === null) {
            $this->error = 'Create a replay context first.';

            return;
        }

        try {
            $steps > 0
                ? $conductor->advance($context, $interval, $steps, $context->version)
                : $conductor->rewind($context, $interval, abs($steps), $context->version);
        } catch (StaleContextVersion $e) {
            // Another window moved this cursor. Say so rather than clobbering their position.
            $this->error = $e->getMessage();
        } catch (CalendarCoverageException $e) {
            $this->error = $e->getMessage();
        }
    }

    private function context(): ?MarketContext
    {
        return $this->contextId === null ? null : MarketContext::find($this->contextId);
    }

    public function render(ChartReadModel $charts, MarketContextBinding $binding)
    {
        $context = $binding->currentOrNull();
        $chart = $this->contextId !== null ? $charts->for($this->symbol, $this->timeframe) : null;

        return view('livewire.market.replay-cursor', [
            'context' => $context,
            'chart' => $chart,
            'barCount' => $chart?->hasData ? count($chart->bars) : 0,
        ]);
    }
}
