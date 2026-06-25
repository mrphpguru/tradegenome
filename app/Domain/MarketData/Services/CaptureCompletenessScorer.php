<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\CaptureCompletenessScore;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Scores forward option-chain capture completeness per (underlying, trading day) for
 * MSC-0 Gate 0. Derive-on-read over option_chain_captures — no new read-path state.
 *
 * "Expected" = the theoretical count of 5-min capture slots across the underlying's
 * session window (the live scheduler runs `market:capture-chains` every 5 min). "Actual" =
 * the distinct 5-min slots actually written (IST-bucketed, dedup-safe against a manual
 * --force re-run inside the same slot). Exchange holidays are not modelled (MarketSession
 * limitation), so a holiday scores ~0 — the caller iterates trading days only.
 */
final class CaptureCompletenessScorer
{
    /** A trading day at/above this fraction of expected slots, baseline frozen, no failures. */
    public const HEALTHY_SCORE = 0.95;

    private const CADENCE_MINUTES = 5;

    public function __construct(private readonly MarketSession $session) {}

    /**
     * Score every configured underlying for one date.
     *
     * @return Collection<int, CaptureCompletenessScore>
     */
    public function scoreDay(CarbonImmutable $date): Collection
    {
        return collect(config('marketdata.capture.underlyings', []))
            ->map(fn (array $spec) => $this->scoreUnderlying($spec, $date))
            ->values();
    }

    /**
     * @param array{name: string, opt: string, fut: array{0: string, 1: string}, session: string} $spec
     */
    public function scoreUnderlying(array $spec, CarbonImmutable $date): CaptureCompletenessScore
    {
        $name = $spec['name'];
        $sessionKey = $spec['session'];

        $startIst = $date->setTimezone('Asia/Kolkata')->startOfDay();
        $endIst = $startIst->addDay();
        $tradeDate = $startIst->toDateString();

        $minutes = $this->session->sessionMinutes($sessionKey) ?? 0;
        $expected = $minutes > 0 ? intdiv($minutes, self::CADENCE_MINUTES) + 1 : 0;

        // whereBetween on instants is timezone-correct regardless of DB storage tz.
        $captures = OptionChainCapture::query()
            ->where('underlying', $name)
            ->where('source', 'kotak')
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

    /** IST 5-min slot key so a duplicate capture inside one slot counts once. */
    private function slotKey(CarbonImmutable $at): string
    {
        $ist = $at->setTimezone('Asia/Kolkata');

        return $ist->startOfMinute()
            ->subMinutes($ist->minute % self::CADENCE_MINUTES)
            ->format('Y-m-d H:i');
    }
}
