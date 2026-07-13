<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Acquisition\Models\DataGap;
use App\Domain\MarketData\Services\CandleHealth;
use App\Domain\MarketData\Services\CaptureHealth;
use App\Domain\MarketData\Services\DataQuality;
use App\Domain\MarketData\Services\FeedHealth;
use App\Domain\MarketData\Services\SchedulerHealth;
use Carbon\CarbonImmutable;
use Livewire\Component;

/**
 * Market Data Operations Center — the landing shell. At-a-glance status tiles for
 * each ops surface, each deriving its own health so the owner sees green/amber/red
 * without opening every page. Round 1 wires the two live monitors (Option Chain,
 * Candle Capture); the remaining four are registered as "soon" placeholders until
 * their panels ship. Read-only — the tiles derive-on-read, actions live on the
 * detail pages.
 */
class OpsCenter extends Component
{
    public function render(
        CaptureHealth $captureHealth,
        CandleHealth $candleHealth,
        FeedHealth $feedHealth,
        SchedulerHealth $schedulerHealth,
        DataQuality $dataQuality,
    ) {
        return view('livewire.market.ops-center', [
            'asOf' => CarbonImmutable::now('Asia/Kolkata'),
            'tiles' => [
                $this->optionChainTile($captureHealth),
                $this->candleTile($candleHealth),
                $this->dataQualityTile($dataQuality),
                $this->repairTile(),
                $this->schedulerTile($schedulerHealth),
                $this->feedTile($feedHealth),
            ],
        ]);
    }

    private function dataQualityTile(DataQuality $quality): array
    {
        try {
            $snap = $quality->snapshot();
            $warns = collect($snap['checks'])->where('status', 'warn')->count();
            $status = $warns === 0 ? 'ok' : 'warn';
            $stat = $warns === 0 ? 'All checks pass' : "{$warns} ".\Illuminate\Support\Str::plural('issue', $warns);
        } catch (\Throwable) {
            $status = 'down';
            $stat = 'Unavailable';
        }

        return [
            'label' => 'Data Quality',
            'desc' => 'Coverage, gaps, and identity/watch-set integrity across both stores.',
            'href' => route('market-data.quality'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

    private function repairTile(): array
    {
        try {
            $open = DataGap::query()->where('status', DataGap::STATUS_OPEN)->count();
            $status = $open === 0 ? 'ok' : 'warn';
            $stat = $open === 0 ? 'No open gaps' : "{$open} open ".\Illuminate\Support\Str::plural('gap', $open);
        } catch (\Throwable) {
            $status = 'down';
            $stat = 'Unavailable';
        }

        return [
            'label' => 'Repair Center',
            'desc' => 'Fill and re-fetch missing sessions — gap-scan, gap-repair.',
            'href' => route('market-data.repair'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

    private function schedulerTile(SchedulerHealth $health): array
    {
        try {
            $snap = $health->snapshot();
            $status = ! $snap['anyMarketOpen'] ? 'ok' : ($snap['healthy'] ? 'ok' : 'warn');
            $stat = ! $snap['anyMarketOpen'] ? 'Markets closed' : ($snap['healthy'] ? 'Jobs firing' : 'A job stalled');
        } catch (\Throwable) {
            $status = 'down';
            $stat = 'Unavailable';
        }

        return [
            'label' => 'Scheduler Health',
            'desc' => 'Confirm the every-minute capture + sync jobs are actually firing.',
            'href' => route('market-data.scheduler'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

    private function feedTile(FeedHealth $health): array
    {
        try {
            $snap = $health->snapshot();
            $up = collect($snap['providers'])->where('status', 'ok')->count();
            $total = count($snap['providers']);
            $status = $snap['healthy'] ? 'ok' : 'down';
            $stat = "{$up}/{$total} feeds up";
        } catch (\Throwable) {
            $status = 'down';
            $stat = 'Unavailable';
        }

        return [
            'label' => 'Feed Status',
            'desc' => 'Broker/provider sessions — Kotak sidecar + SmartAPI connectivity.',
            'href' => route('market-data.feed'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

    private function optionChainTile(CaptureHealth $health): array
    {
        try {
            $snap = $health->snapshot();
            $fresh = collect($snap['rows'])->reject(fn ($r) => $r['stale'])->count();
            $total = count($snap['rows']);
            $status = ! $snap['connected'] ? 'down' : ($snap['healthy'] ? 'ok' : 'warn');
            $stat = ! $snap['connected'] ? 'Broker disconnected' : "{$fresh}/{$total} fresh";
        } catch (\Throwable) {
            $status = 'down';
            $stat = 'Unavailable';
        }

        return [
            'label' => 'Option Chain Monitor',
            'desc' => 'Live Kotak option-chain capture per underlying + daily completeness.',
            'href' => route('capture-status'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

    private function candleTile(CandleHealth $health): array
    {
        try {
            $snap = $health->snapshot();
            $ok = collect($snap['rows'])->reject(fn ($r) => $r['stale'] || $r['gappy'])->count();
            $total = count($snap['rows']);
            $status = $snap['healthy'] ? 'ok' : 'warn';
            $stat = "{$ok}/{$total} healthy · {$snap['summary']['retentionDays']}d history";
        } catch (\Throwable) {
            $status = 'down';
            $stat = 'Unavailable';
        }

        return [
            'label' => 'Candle Capture Monitor',
            'desc' => 'Near-live 1-min candle sync freshness + today\'s coverage.',
            'href' => route('market-data.candles'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

}
