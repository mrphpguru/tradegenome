<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\DTOs\LiquidityContext;
use App\Domain\MarketData\Enums\Timeframe;
use Carbon\CarbonImmutable;

/**
 * LE-1 · the Liquidity Engine's public output (LE-1 §6). Carries the scored zone
 * substrate plus the four Card 1 reads (barriers, next event, market context, map).
 * Derive-on-read; nothing is stored. When the inputs are missing it degrades honestly
 * (`reason` set, empty barriers/map) rather than fabricating levels.
 *
 * @param array<int, LiquidityZone> $zones
 */
final readonly class LiquidityResult
{
    public const VERSION = 'le-1';

    /** @param array<int, LiquidityZone> $zones */
    public function __construct(
        public string $instrument,
        public CarbonImmutable $asOf,
        public Timeframe $timeframe,
        public float $currentPrice,
        public array $zones,
        public Barrier $barrierAbove,
        public Barrier $barrierBelow,
        public ?LiquidityEvent $nextEvent,
        public ?MarketContext $marketContext,
        public LiquidityMap $map,
        public ?string $reason,           // set when degraded (NO_PRICE_DATA / WARMUP)
        public string $engineVersion,
    ) {}

    public function hasData(): bool
    {
        return $this->reason === null;
    }

    /** Honest "can't read liquidity" result — empty barriers/map, never fabricated. */
    public static function degraded(
        string $instrument,
        CarbonImmutable $asOf,
        Timeframe $timeframe,
        string $reason,
    ): self {
        return new self(
            instrument: $instrument,
            asOf: $asOf,
            timeframe: $timeframe,
            currentPrice: 0.0,
            zones: [],
            barrierAbove: Barrier::none(),
            barrierBelow: Barrier::none(),
            nextEvent: null,
            marketContext: null,
            map: LiquidityMap::empty(),
            reason: $reason,
            engineVersion: self::VERSION,
        );
    }

    /**
     * Fills the OE-1 `LiquidityContext` seam (reserved in MSE-1A). OE↔LE fusion is
     * deferred (LE-1A Phase 3), so this returns the empty context for now — the seam is
     * preserved without coupling OE to LE yet.
     */
    public function toLiquidityContext(): LiquidityContext
    {
        return new LiquidityContext;
    }
}
