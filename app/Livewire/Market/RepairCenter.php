<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Acquisition\Models\DataGap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Repair Center — the action surface for filling missing market-data. Lists open gaps
 * and runs the detect/repair commands from the page instead of the CLI. Heavy repairs
 * are bounded (market:gap-repair --max) so a click can't stampede the provider.
 */
class RepairCenter extends Component
{
    public ?string $flash = null;
    public bool $flashOk = false;

    public function gapScan(): void
    {
        $this->run('market:gap-scan', [], 'Gap scan complete.');
    }

    public function gapRepair(): void
    {
        $this->run('market:gap-repair', ['--max' => 25], 'Repair run complete (up to 25 gaps attempted).');
    }

    private function run(string $command, array $args, string $ok): void
    {
        try {
            Artisan::call($command, $args);
            $this->flash = $ok;
            $this->flashOk = true;
        } catch (\Throwable $e) {
            $this->flash = $command.' failed: '.$e->getMessage();
            $this->flashOk = false;
        }
    }

    public function render()
    {
        $gaps = DataGap::query()
            ->with('instrument')
            ->whereIn('status', [DataGap::STATUS_OPEN, DataGap::STATUS_REPAIRING])
            ->orderByDesc('gap_date')
            ->limit(200)
            ->get()
            ->map(fn (DataGap $g) => [
                'instrument' => $g->instrument?->symbol ?? ('#'.$g->instrument_id),
                'timeframe' => $g->timeframe,
                'provider' => $g->provider,
                'date' => $g->gap_date?->format('d M Y'),
                'status' => $g->status,
                'expected' => $g->expected_bars,
                'actual' => $g->actual_bars,
                'attempts' => $g->attempts,
                'lastError' => $g->last_error,
            ]);

        return view('livewire.market.repair-center', [
            'gaps' => $gaps,
            'openCount' => $gaps->where('status', DataGap::STATUS_OPEN)->count(),
            'asOf' => CarbonImmutable::now('Asia/Kolkata'),
        ]);
    }
}
