<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\InstrumentCockpitAssembler;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * MK-1 Instrument Cockpit (Simple-view MVP). The decision front door reached by
 * clicking an instrument on /admin/markets. Holds only the view toggle; all data
 * comes from the read-only InstrumentCockpitAssembler each render. Pro / DEBRIEF are
 * later phases — the toggle is scaffolded but Pro currently shows a placeholder.
 */
#[Layout('components.app-layout')]
class InstrumentCockpit extends Component
{
    public string $instrument = 'NIFTY';

    public string $view = 'simple';

    public function mount(string $instrument): void
    {
        $this->instrument = strtoupper(trim($instrument));
    }

    public function setView(string $view): void
    {
        $this->view = $view === 'pro' ? 'pro' : 'simple';
    }

    public function render(InstrumentCockpitAssembler $assembler)
    {
        // DIAGNOSTIC (2026-07-21): this surface returned bare 500s during market hours on
        // 2026-07-21 with NO exception in laravel.log. Catch and log the throwable with timing and
        // memory, then degrade to an error state rather than taking the page down — an assembler
        // fault is not a reason to lose the whole surface. Fatals (memory/time) escape this and are
        // caught by CaptureFatalErrors middleware instead. Remove both once the cause is known.
        $started = microtime(true);

        try {
            $cockpit = $assembler->assemble((int) auth()->id(), $this->instrument);
        } catch (\Throwable $e) {
            Log::error('cockpit-diagnostic: assembler threw — '.$e->getMessage(), [
                'instrument' => $this->instrument,
                'exception' => $e::class,
                'file' => $e->getFile().':'.$e->getLine(),
                'elapsed_s' => round(microtime(true) - $started, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
                'trace' => collect($e->getTrace())->take(6)
                    ->map(fn ($f) => ($f['class'] ?? '').($f['type'] ?? '').($f['function'] ?? '')
                        .' ('.basename($f['file'] ?? '?').':'.($f['line'] ?? '?').')')
                    ->all(),
            ]);

            return view('livewire.market.instrument-cockpit-unavailable', [
                'instrument' => $this->instrument,
                'reason' => $e::class,
            ]);
        }

        $elapsed = round(microtime(true) - $started, 2);
        if ($elapsed > 5) {
            Log::warning('cockpit-diagnostic: slow assemble', [
                'instrument' => $this->instrument,
                'elapsed_s' => $elapsed,
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            ]);
        }

        return view('livewire.market.instrument-cockpit', ['c' => $cockpit]);
    }
}
