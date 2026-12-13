<?php

namespace App\Livewire\Market;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoConnector;
use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use App\Domain\MarketData\Services\CaptureHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Livewire\Component;

/**
 * Admin monitor for the forward option-chain capture (MD-2). Polls the shared
 * CaptureHealth snapshot so the owner can confirm at a glance that the archive is
 * filling through the trading day, and spot a dropped session or stale market.
 *
 * The Kotak session lives in the sidecar's memory and lapses daily — the two
 * actions here let the owner restore it and force an immediate capture from the
 * page, instead of SSHing in to run the CLI every morning.
 */
class CaptureStatus extends Component
{
    public ?string $flash = null;

    public bool $flashOk = false;

    /** Month shown in the day-wise completeness matrix, as 'Y-m' (IST). */
    public string $month = '';

    public function mount(): void
    {
        $this->month = CarbonImmutable::now('Asia/Kolkata')->format('Y-m');
    }

    public function prevMonth(): void
    {
        $this->month = $this->monthStart()->subMonth()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $candidate = $this->monthStart()->addMonth();
        if ($candidate->lte(CarbonImmutable::now('Asia/Kolkata')->startOfMonth())) {
            $this->month = $candidate->format('Y-m');
        }
    }

    private function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->month.'-01', 'Asia/Kolkata')->startOfMonth();
    }

    /** Re-establish the Kotak session via the sidecar (hands-off if KOTAK_TOTP_SECRET is set). */
    public function reconnect(KotakNeoConnector $connector): void
    {
        try {
            $connector->connect(userId: (int) auth()->id());
            $this->flashMessage('Broker reconnected — captures will resume on the next cycle.', true);
        } catch (\Throwable $e) {
            $this->flashMessage('Reconnect failed: '.$e->getMessage(), false);
        }
    }

    /** Run one capture immediately so a stale market fills now instead of waiting for the 5-min cycle. */
    public function captureNow(): void
    {
        try {
            Artisan::call('market:capture-chains');
            $this->flashMessage('Capture run triggered.', true);
        } catch (\Throwable $e) {
            $this->flashMessage('Capture failed: '.$e->getMessage(), false);
        }
    }

    private function flashMessage(string $message, bool $ok): void
    {
        $this->flash = $message;
        $this->flashOk = $ok;
    }

    public function render(CaptureHealth $health)
    {
        return view('livewire.market.capture-status', $health->snapshot() + $this->completenessMatrix());
    }

    /**
     * Day-wise completeness matrix for the selected month — trading days (rows) ×
     * configured underlyings (columns), from the persisted `capture_completeness_daily`
     * rollup. Only days with at least one scored row appear, so exchange holidays
     * (which the scorer is not aware of) never show as false gaps.
     *
     * @return array{matrixMonthLabel: string, matrixUnderlyings: list<string>, matrixRows: list<array<string, mixed>>, matrixHasNext: bool, matrixHealthyDays: int}
     */
    private function completenessMatrix(): array
    {
        $start = $this->monthStart();
        $end = $start->endOfMonth();

        $underlyings = collect(config('marketdata.capture.underlyings', []))
            ->pluck('name')->values()->all();

        $byDate = CaptureCompletenessDaily::query()
            ->whereBetween('trade_date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy(fn ($r) => CarbonImmutable::parse($r->trade_date)->format('Y-m-d'));

        $rows = $byDate->keys()->sort()->reverse()->values()->map(function (string $date) use ($byDate, $underlyings) {
            $dayRows = $byDate[$date]->keyBy('underlying');
            $cells = [];
            $allHealthy = true;

            foreach ($underlyings as $u) {
                $row = $dayRows[$u] ?? null;
                $allHealthy = $allHealthy && $row !== null && (bool) $row->healthy;
                $cells[$u] = $row === null ? null : [
                    'score' => (float) $row->score,
                    'healthy' => (bool) $row->healthy,
                    'actual' => (int) $row->actual_slots,
                    'expected' => (int) $row->expected_slots,
                    'failed' => (int) $row->status_failed,
                    'baseline' => (bool) $row->baseline_present,
                ];
            }

            return [
                'date' => $date,
                'label' => CarbonImmutable::parse($date)->format('D d'),
                'cells' => $cells,
                'allHealthy' => $allHealthy,
            ];
        })->all();

        return [
            'matrixMonthLabel' => $start->format('F Y'),
            'matrixUnderlyings' => $underlyings,
            'matrixRows' => $rows,
            'matrixHasNext' => $start->addMonth()->lte(CarbonImmutable::now('Asia/Kolkata')->startOfMonth()),
            'matrixHealthyDays' => collect($rows)->where('allHealthy', true)->count(),
        ];
    }
}
