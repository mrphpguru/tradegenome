<?php

namespace App\Domain\MarketData\OptionStructure\Pipeline;

use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;

/**
 * The single per-capture entry point (docs/option-structure-engine/12; orchestration). Resolves a
 * capture's daily baseline and drives it through the one canonical OptionStructurePipeline. Both the
 * backfill CLI and the live-ingestion hook call this — the ONLY difference is where the capture's
 * ordinal comes from (batch loop position vs incremental count), exactly like Backtest ≡ Forward
 * differs only in where T comes from. The detector chain is identical.
 */
final class CaptureProcessor
{
    public const CADENCE = 'oc5m';

    public function __construct(private readonly OptionStructurePipeline $pipeline) {}

    /**
     * Process one capture at its known ordinal within its (underlying, expiry) scope.
     *
     * @return array{primary:int,dynamics:int,archetype:int}
     */
    public function process(OptionChainCapture $capture, int $index): array
    {
        return $this->pipeline->runCapture($capture, $this->baselineFor($capture), $index, self::CADENCE);
    }

    /** The capture's ordinal = how many captures in its scope were confirmed before it (live path). */
    public function resolveIndex(OptionChainCapture $capture): int
    {
        return OptionChainCapture::query()
            ->where('underlying', $capture->underlying)
            ->whereDate('expiry_date', $capture->expiry_date)
            ->where(fn ($q) => $q->where('captured_at', '<', $capture->captured_at)
                ->orWhere(fn ($q) => $q->where('captured_at', $capture->captured_at)->where('id', '<', $capture->id)))
            ->count();
    }

    private function baselineFor(OptionChainCapture $capture): ?OptionChainDailyBaseline
    {
        return OptionChainDailyBaseline::query()
            ->where('instrument', $capture->underlying)
            ->whereDate('trade_date', $capture->captured_at)
            ->first();
    }
}
