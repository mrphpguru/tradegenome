<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\DTOs\CaptureCompletenessScore;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Scores forward option-chain capture completeness per (underlying, trading day) for
 * MSC-0 Gate 0. Derive-on-read over option_chain_captures — no new read-path state.
 *
 * "Expected" = the theoretical count of capture slots across the underlying's session window
 * at the configured cadence (the live scheduler runs `market:capture-chains` at that cadence).
 * "Actual" = the distinct cadence slots actually written (IST-bucketed, dedup-safe against a
 * manual --force re-run inside the same slot). Exchange holidays are not modelled
 * (MarketSession limitation), so a holiday scores ~0 — the caller iterates trading days only.
 */
final class CaptureCompletenessScorer
{
    /** A trading day at/above this fraction of expected slots, baseline frozen, no failures. */
    public const HEALTHY_SCORE = 0.95;

    private readonly int $cadenceMinutes;

    public function __construct(
        private readonly MarketSession $session,
        private readonly ActiveCollectionCatalog $collection,
    ) {
        // Lockstep with the scheduler; min 1 so the slot math can't divide by zero.
        $this->cadenceMinutes = max(1, (int) config('marketdata.capture.cadence_minutes', 5));
    }

    /**
     * Score every collecting underlying for one date (active option_chain policies).
     *
     * @return Collection<int, CaptureCompletenessScore>
     */
    public function scoreDay(CarbonImmutable $date): Collection
    {
        return collect($this->collection->optionChainSpecs())
            ->map(fn (array $spec) => $this->scoreUnderlying($spec, $date))
            ->values();
    }

    /**
     * @param  array{name: string, opt: string, fut: array{0: string, 1: string}, session: string}  $spec
     */
    public function scoreUnderlying(array $spec, CarbonImmutable $date): CaptureCompletenessScore
    {
        $name = $spec['name'];
        $sessionKey = $spec['session'];

        $startIst = $date->setTimezone('Asia/Kolkata')->startOfDay();
        $endIst = $startIst->addDay();
        $tradeDate = $startIst->toDateString();

        // that day's hours, not today's: MCX closes 23:30 or 23:55 with US daylight saving (found 27 Nov 2026)
        $minutes = $this->session->sessionMinutes($sessionKey, $startIst->setTime(12, 0)) ?? 0;
        $expected = $minutes > 0 ? intdiv($minutes, $this->cadenceMinutes) + 1 : 0;

        // whereBetween on instants is timezone-correct regardless of DB storage tz.
        // Any live provider counts toward continuity (kotak | smartapi); only the EOD
        // bhavcopy backfill is excluded — it isn't a forward 5-min/1-min slot.
        $captures = OptionChainCapture::query()
            ->where('underlying', $name)
            ->where('source', '!=', 'bhavcopy')
            ->whereBetween('captured_at', [$startIst, $endIst])
            ->get(['captured_at', 'status', 'leg_count']);

        $actual = $captures
            ->map(fn ($c) => $this->slotKey(CarbonImmutable::parse($c->captured_at)))
            ->unique()
            ->count();

        $statusMix = [
            'ok' => $captures->where('status', 'ok')->count(),
            'partial' => $captures->where('status', 'partial')->count(),
            'failed' => $captures->where('status', 'failed')->count(),
        ];

        $legCountMin = $captures->isNotEmpty() ? (int) $captures->min('leg_count') : null;

        $baselinePresent = OptionChainDailyBaseline::query()
            ->where('instrument', $name)
            ->whereDate('trade_date', $tradeDate)
            ->exists();

        $score = $expected > 0 ? round(min(1.0, $actual / $expected), 4) : 0.0;
        $healthy = $score >= self::HEALTHY_SCORE && $baselinePresent && $statusMix['failed'] === 0;

        return new CaptureCompletenessScore(
            tradeDate: $tradeDate,
            underlying: $name,
            session: $sessionKey,
            expectedSlots: $expected,
            actualSlots: $actual,
            score: $score,
            statusMix: $statusMix,
            legCountMin: $legCountMin,
            baselinePresent: $baselinePresent,
            healthy: $healthy,
        );
    }

    /** IST cadence-slot key so duplicate captures inside one slot count once. */
    private function slotKey(CarbonImmutable $at): string
    {
        $ist = $at->setTimezone('Asia/Kolkata');

        return $ist->startOfMinute()
            ->subMinutes($ist->minute % $this->cadenceMinutes)
            ->format('Y-m-d H:i');
    }
}
