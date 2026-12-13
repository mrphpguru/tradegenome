<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\CandleHealth;
use App\Domain\MarketData\Services\CaptureHealth;
use App\Domain\MarketData\Services\DataQuality;
use App\Domain\MarketData\Services\FeedHealth;
use App\Domain\MarketData\Services\SchedulerHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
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
                $this->schedulerTile($schedulerHealth),
                $this->feedTile($feedHealth),
                $this->feedGuardTile(),
            ],
        ]);
    }

    /**
     * The Feed Guard (docs/api-work/17 §3.8): Sentinel's worker that watches every option-chain minute, re-pulls a missed
     * one through the other broker, checks logins and request budgets, and alerts on Telegram. Its own state file is read.
     */
    private function feedGuardTile(): array
    {
        $file = rtrim((string) config('sentinel.logs_root'), '/').'/chain_health.json';
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $checked = isset($state['checked_utc']) ? CarbonImmutable::parse($state['checked_utc']) : null;
        $incidents = collect($state['items'] ?? [])->filter(fn ($i) => ! empty($i['incident']));
        [$status, $stat] = match (true) {
            $checked === null || $checked->lt(CarbonImmutable::now()->subMinutes(2)) => ['down', 'Not running'],
            $incidents->isNotEmpty() => ['warn', $incidents->keys()->implode(', ').' missing minutes'],
            ($state['state'] ?? '') === 'watching' => ['ok', 'Watching · nothing missing'],
            default => ['ok', ucfirst((string) ($state['state'] ?? 'idle'))],
        };

        return [
            'label' => 'Feed Guard',
            'desc' => 'Every minute: re-pulls a missed option-chain minute through the other broker, checks logins and request budgets, alerts on Telegram.',
            'href' => route('market-data.feed'),
            'status' => $status,
            'stat' => $stat,
        ];
    }

    private function dataQualityTile(DataQuality $quality): array
    {
        try {
            $snap = $quality->snapshot();
            $warns = collect($snap['checks'])->where('status', 'warn')->count();
            $status = $warns === 0 ? 'ok' : 'warn';
            $stat = $warns === 0 ? 'All checks pass' : "{$warns} ".Str::plural('issue', $warns);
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
            'desc' => '1-minute bar freshness in the canonical store + today\'s coverage.',
            'href' => route('market-data.candles'),
            'status' => $status,
            'stat' => $stat,
        ];
    }
}
