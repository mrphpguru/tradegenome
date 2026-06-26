<?php

namespace App\Domain\Execution\Actions;

use App\Domain\Execution\DTOs\EntryStructureStamp;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainDailyBaseline;
use App\Domain\MarketData\Services\ArchetypeClassifier;
use App\Domain\MarketData\Services\InstrumentResolver;
use App\Domain\MarketData\Services\PrimitiveBuilder;
use Carbon\CarbonImmutable;

/**
 * Execution Stamping (MSC Phase 1, docs/MK-1_PHASE1_BUILD_PACKAGE.md §1).
 *
 * Stamps the market structure active at trade entry onto the execution, so the Mirror can
 * bucket outcomes by archetype later. Deliberately OUTSIDE the deterministic replay path
 * (ExecutionLifecycleOrchestrator) — it depends on the option-chain warehouse, which may not
 * yet hold a capture near the fill, so it must never block an open/close/replay. Touches only
 * the entry_* columns — never realized_pnl / realized_r.
 *
 * Idempotent: captures are immutable, so a recompute under the same registry version overwrites
 * with identical values; a registry overhaul re-derives the archetype from the stored capture
 * with no new market data. entry_stamped_at is set only on success, so a row with no capture near
 * entry (or an unresolvable underlying, or a degraded chain) stays null and is naturally retryable.
 * This stamp is NON-BACKFILLABLE for trades taken before the warehouse existed — those stay null.
 */
final class StampEntryStructureAction
{
    public function __construct(
        private readonly InstrumentResolver $resolver,
        private readonly PrimitiveBuilder $builder,
        private readonly ArchetypeClassifier $classifier,
    ) {}

    public function execute(StrategyExecution $execution): ?EntryStructureStamp
    {
        $entryAt = $this->entryMoment($execution);
        if (! $this->isEligible($execution) || $entryAt === null) {
            return null;
        }

        $instrument = $this->resolver->resolve($execution);
        if ($instrument === null) {
            return null; // underlying unresolvable — leave null, retryable
        }

        // Stamp the traded expiry for options; for a future/index symbol the warehouse already
        // auto-rolls to the nearest expiry, so don't constrain it.
        $expiry = $instrument->option_type !== null ? $instrument->expiry_date : null;

        $capture = $this->entryCapture($instrument->name, $entryAt, $expiry);
        if ($capture === null) {
            return null; // no healthy capture at-or-before entry — forward-only, retryable
        }

        $primitives = $this->builder->build($capture, $this->baselineFor($capture));
        $classification = $this->classifier->classify($primitives);

        $execution->forceFill([
            'entry_archetype'         => $classification->archetypeId,
            'entry_archetype_version' => $classification->registryVersion,
            'entry_support'           => $primitives->putWall,
            'entry_resistance'        => $primitives->callWall,
            'entry_clarity'           => $primitives->clarity,
            'entry_dte'               => $primitives->dte,
            'entry_capture_id'        => $capture->id,
            'entry_stamped_at'        => now(),
        ])->save();

        return new EntryStructureStamp(
            archetype: $classification->archetypeId,
            archetypeVersion: $classification->registryVersion,
            support: $primitives->putWall,
            resistance: $primitives->callWall,
            clarity: $primitives->clarity,
            dte: $primitives->dte,
            captureId: (int) $capture->id,
        );
    }

    /**
     * The recorded entry time: the first fill's executed_at (true for imported trades),
     * falling back to the lifecycle opened_at.
     */
    private function entryMoment(StrategyExecution $execution): ?CarbonImmutable
    {
        $firstFill = $execution->legs()->orderBy('executed_at')->first()?->executed_at
            ?? $execution->opened_at;

        return $firstFill !== null ? CarbonImmutable::parse($firstFill) : null;
    }

    /**
     * Nearest healthy capture at-or-before entry for the resolved underlying. status='ok' is the
     * health gate (mirrors DailyBaselineRecorder) — never stamp structure off a degraded chain.
     */
    private function entryCapture(string $underlying, CarbonImmutable $entryAt, $expiry): ?OptionChainCapture
    {
        return OptionChainCapture::query()
            ->where('underlying', $underlying)
            ->where('status', 'ok')
            ->where('captured_at', '<=', $entryAt)
            ->when($expiry !== null, fn ($q) => $q->whereDate('expiry_date', $expiry))
            ->with('strikes')
            ->latest('captured_at')
            ->first();
    }

    private function baselineFor(OptionChainCapture $capture): ?OptionChainDailyBaseline
    {
        $tradeDate = CarbonImmutable::parse($capture->captured_at)->timezone('Asia/Kolkata')->toDateString();

        return OptionChainDailyBaseline::query()
            ->where('instrument', $capture->underlying)
            ->whereDate('trade_date', $tradeDate)
            ->with('capture.strikes')
            ->first();
    }

    private function isEligible(StrategyExecution $execution): bool
    {
        return in_array($execution->status, [ExecutionStatus::Open, ExecutionStatus::Closed], true)
            && $execution->symbol !== null
            && $execution->market !== null;
    }
}
