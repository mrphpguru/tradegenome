<?php

namespace App\Domain\MarketData\Services;

use App\Domain\Dataset\Models\MarketCandle;
use Carbon\CarbonImmutable;

/**
 * Health of the near-live 1-min candle sync (candles:sync-live → market_candles),
 * shared by the admin Candle Capture Monitor. For each watch instrument it reports
 * the last stored bar, its freshness vs the every-minute sync, and how much of
 * today's session has actually been captured (actual vs expected bars). Read-only,
 * derive-on-read — it never writes.
 *
 * The instrument → session map mirrors SyncLiveCandlesCommand::INSTRUMENTS (the 9
 * watch names); the session key drives market-hours + expected-bar math so a market
 * that hasn't opened yet never reads as a gap.
 */
final class CandleHealth
{
    /** Sync runs every minute (10-min overlapping window); an open market with nothing fresher is stale. */
    public const STALE_MINUTES = 10;

    /** SmartAPI historical can trail by a bar or two; only flag a coverage hole beyond this. */
    public const GAP_TOLERANCE = 3;

    public const GRANULARITY = 'm1';

    /** name => market-hours session key (see MarketSession). */
    private const INSTRUMENTS = [
        'NIFTY'      => 'nse',
        'BANKNIFTY'  => 'nse',
        'FINNIFTY'   => 'nse',
        'MIDCPNIFTY' => 'nse',
        'SENSEX'     => 'nse',
        'CRUDEOIL'   => 'mcx',
        'NATURALGAS' => 'mcx',
        'GOLD'       => 'mcx',
        'SILVER'     => 'mcx',
    ];

    public function __construct(private readonly MarketSession $session) {}

    /**
     * @return array{healthy: bool, asOf: CarbonImmutable, rows: array<int, array<string, mixed>>, summary: array<string, mixed>}
     */
    public function snapshot(): array
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $todayStart = $now->startOfDay();
        $problems = false;
        $rows = [];

        foreach (self::INSTRUMENTS as $name => $sessionKey) {
            $open = $this->session->isOpen($sessionKey, $now);

            $last = MarketCandle::query()
                ->where('instrument', $name)
                ->where('granularity', self::GRANULARITY)
                ->orderByDesc('ts')
                ->first();

            $lastAt = $last ? CarbonImmutable::parse($last->ts)->timezone('Asia/Kolkata') : null;
            $age = $lastAt ? (int) abs(round($lastAt->diffInMinutes($now))) : null;

            $todayBars = MarketCandle::query()
                ->where('instrument', $name)
                ->where('granularity', self::GRANULARITY)
                ->where('ts', '>=', $todayStart)
                ->count();

            $expected = $this->session->expectedElapsedMinutes($sessionKey, $now);
            $hasExpectation = $expected !== null && $expected > 0;
            $missing = $hasExpectation ? max(0, $expected - $todayBars) : null;
            $coverage = $hasExpectation ? min(1.0, $todayBars / $expected) : null;

            $retentionDays = (int) MarketCandle::query()
                ->where('instrument', $name)
                ->where('granularity', self::GRANULARITY)
                ->selectRaw('COUNT(DISTINCT DATE(ts)) c')
                ->value('c');

            $stale = $open && ($last === null || ($age !== null && $age > self::STALE_MINUTES));
            $gappy = $missing !== null && $missing > self::GAP_TOLERANCE;
            $problems = $problems || $stale || $gappy;

            $status = match (true) {
                $stale => 'stale',
                $gappy => 'gap',
                $open => 'live',
                default => 'idle',
            };

            $rows[] = [
                'name' => $name,
                'session' => $sessionKey,
                'open' => $open,
                'lastAt' => $lastAt,
                'age' => $age,
                'todayBars' => $todayBars,
                'expected' => $expected,
                'missing' => $missing,
                'coverage' => $coverage,
                'retentionDays' => $retentionDays,
                'stale' => $stale,
                'gappy' => $gappy,
                'status' => $status,
            ];
        }

        return [
            'healthy' => ! $problems,
            'asOf' => $now,
            'rows' => $rows,
            'summary' => $this->summary(),
        ];
    }

    /**
     * Store-level facts for the header strip.
     *
     * @return array{totalRows: int, m1Rows: int, instruments: int, sources: list<string>, earliest: ?CarbonImmutable, latest: ?CarbonImmutable, retentionDays: int, missingIdentity: int}
     */
    private function summary(): array
    {
        $span = MarketCandle::query()->selectRaw('MIN(ts) lo, MAX(ts) hi')->first();

        return [
            'totalRows' => (int) MarketCandle::query()->count(),
            'm1Rows' => (int) MarketCandle::query()->where('granularity', self::GRANULARITY)->count(),
            'instruments' => (int) MarketCandle::query()->distinct()->count('instrument'),
            'sources' => MarketCandle::query()->distinct()->orderBy('source')->pluck('source')->all(),
            'earliest' => $span?->lo ? CarbonImmutable::parse($span->lo)->timezone('Asia/Kolkata') : null,
            'latest' => $span?->hi ? CarbonImmutable::parse($span->hi)->timezone('Asia/Kolkata') : null,
            'retentionDays' => (int) MarketCandle::query()
                ->where('granularity', self::GRANULARITY)
                ->selectRaw('COUNT(DISTINCT DATE(ts)) c')->value('c'),
            'missingIdentity' => (int) MarketCandle::query()->whereNull('instrument_id')->count(),
        ];
    }
}
