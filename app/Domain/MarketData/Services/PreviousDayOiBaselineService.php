<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\DTOs\StrikeOiBaseline;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * MF-16 (Phase 0, docs/audit/2026-07-27-market-data-warehouse-audit.md) — the previous trading
 * day's per-strike OI, for overnight ΔOI comparisons. This is deliberately NOT "the previous
 * capture": diffing against whatever capture happened to run before the current one silently
 * produces a false defend/cover reading across any capture gap (the exact bug MF-16 exists to
 * close).
 *
 * No new storage: bhavcopy backfill already writes full per-strike captures
 * (BhavcopyBackfillService), so the previous day's OI is already sitting in
 * option_chain_captures/_strikes — this is a read-side accessor over that, not a new table.
 * Prefers `source=bhavcopy` (authoritative EOD OI) for the prior day; falls back to that day's
 * last capture by any source (needed for MCX, whose bhavcopy is bot-blocked — TD-10 — so it has
 * no bhavcopy rows at all).
 */
final class PreviousDayOiBaselineService
{
    /**
     * @return Collection<int, StrikeOiBaseline> empty if no prior-day capture exists for this
     *   underlying+expiry (e.g. a newly-onboarded instrument, or a gap bhavcopy hasn't filled yet)
     */
    public function forExpiry(string $underlying, string $expiryDate, CarbonImmutable $beforeDate): Collection
    {
        $capture = $this->priorCapture($underlying, $expiryDate, $beforeDate, 'bhavcopy')
            ?? $this->priorCapture($underlying, $expiryDate, $beforeDate);

        if ($capture === null) {
            return collect();
        }

        return $capture->strikes->map(fn ($s) => new StrikeOiBaseline(
            strike: (float) $s->strike,
            ceOi: (int) $s->ce_oi,
            peOi: (int) $s->pe_oi,
        ))->values();
    }

    private function priorCapture(string $underlying, string $expiryDate, CarbonImmutable $beforeDate, ?string $source = null): ?OptionChainCapture
    {
        return OptionChainCapture::query()
            ->with('strikes')
            ->where('underlying', $underlying)
            ->whereDate('expiry_date', $expiryDate)
            ->where('status', 'ok')
            ->where('captured_at', '<', $beforeDate->startOfDay())
            ->when($source !== null, fn ($q) => $q->where('source', $source))
            ->orderByDesc('captured_at')
            ->first();
    }
}
