<?php

namespace App\Domain\MarketData\Services;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Acquisition\Models\DataGap;
use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-quality / integrity checks across the market-data warehouse for the Operations
 * Center — open gaps, candle identity migration, watch-set population, retention depth,
 * and the latest capture-completeness score. Read-only; each check reports a status the
 * UI colours (ok / warn / info) plus a plain value and a short hint.
 */
final class DataQuality
{
    /**
     * @return array{healthy: bool, asOf: CarbonImmutable, checks: array<int, array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $checks = [
            $this->openGaps(),
            $this->candleIdentity(),
            $this->watchSet(),
            $this->retention(),
            $this->completeness(),
        ];

        return [
            'healthy' => collect($checks)->doesntContain(fn ($c) => $c['status'] === 'warn'),
            'asOf' => CarbonImmutable::now('Asia/Kolkata'),
            'checks' => $checks,
        ];
    }

    private function openGaps(): array
    {
        $open = DataGap::query()->where('status', DataGap::STATUS_OPEN)->count();

        return [
            'label' => 'Open data gaps',
            'value' => (string) $open,
            'status' => $open === 0 ? 'ok' : 'warn',
            'hint' => $open === 0 ? 'No missing sessions recorded' : 'Sessions detected missing — see Repair Center',
        ];
    }

    private function candleIdentity(): array
    {
        $total = MarketCandle::query()->count();
        $missing = MarketCandle::query()->whereNull('instrument_id')->count();

        return [
            'label' => 'Candle canonical identity',
            'value' => $total === 0 ? '—' : number_format($total - $missing).' / '.number_format($total).' mapped',
            'status' => $missing > 0 ? 'warn' : 'ok',
            'hint' => $missing > 0 ? 'instrument_id NULL — run market:identity-migrate' : 'All candles mapped to canonical instruments',
        ];
    }

    private function watchSet(): array
    {
        if (! Schema::hasTable('watch_set')) {
            return ['label' => 'Watch set', 'value' => 'n/a', 'status' => 'info', 'hint' => 'watch_set table not present'];
        }

        $count = DB::table('watch_set')->count();

        return [
            'label' => 'Watch set populated',
            'value' => (string) $count,
            'status' => $count === 0 ? 'warn' : 'ok',
            'hint' => $count === 0 ? 'Empty — market:data-health is blind to the live sync' : 'Canonical acquisition units registered',
        ];
    }

    private function retention(): array
    {
        $days = (int) MarketCandle::query()
            ->where('granularity', 'm1')
            ->selectRaw('COUNT(DISTINCT DATE(ts)) c')->value('c');

        return [
            'label' => 'Candle history depth (m1)',
            'value' => $days.' '.\Illuminate\Support\Str::plural('session', $days),
            'status' => 'info',
            'hint' => 'Distinct trading sessions of 1-min candles stored',
        ];
    }

    private function completeness(): array
    {
        $latest = CaptureCompletenessDaily::query()->max('trade_date');
        if ($latest === null) {
            return ['label' => 'Capture completeness', 'value' => '—', 'status' => 'info', 'hint' => 'No scored days yet'];
        }

        $rows = CaptureCompletenessDaily::query()->where('trade_date', $latest)->get();
        $healthy = $rows->where('healthy', true)->count();
        $total = $rows->count();

        return [
            'label' => 'Latest completeness ('.CarbonImmutable::parse($latest)->format('d M').')',
            'value' => "{$healthy}/{$total} underlyings healthy",
            'status' => $healthy === $total ? 'ok' : 'warn',
            'hint' => 'From the daily capture:completeness scorer',
        ];
    }
}
