<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\CaptureCompletenessDaily;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data-quality / integrity checks across the market-data warehouse for the Operations
 * Center — watch-set population, the canonical bar store's history depth, and the latest
 * capture-completeness score. Read-only; each check reports a status the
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
            'hint' => $count === 0 ? 'Empty — no instrument is registered for acquisition' : 'Canonical acquisition units registered',
        ];
    }

    private function retention(): array
    {
        $first = DB::table('instrument_bars')->where('granularity', 'm1')->min('ts_utc');  // one index lookup
        if ($first === null) {
            return ['label' => 'Bar history (m1)', 'value' => '—', 'status' => 'info', 'hint' => 'No 1-minute bars stored yet'];
        }
        $from = CarbonImmutable::parse($first);

        return [
            'label' => 'Bar history (m1)',
            'value' => 'since '.$from->format('d M Y'),
            'status' => 'info',
            'hint' => 'Earliest 1-minute bar in the canonical store (instrument_bars)',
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
