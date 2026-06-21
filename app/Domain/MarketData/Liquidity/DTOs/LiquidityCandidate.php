<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use Carbon\CarbonImmutable;

/**
 * LE-1A Step 2 · one RAW liquidity candidate — a level a source emits before any
 * scoring, freshness, confluence, ranking, or filtering (those are later steps). The
 * atomic unit of `LiquidityInputs`. `timestamp` is when the level formed/was captured
 * (null for timeless levels like round numbers); `metadata` carries source-specific
 * facts (OI size, swing window, migration from/to) for later steps — never a score.
 *
 * @param array<string, mixed> $metadata
 */
final readonly class LiquidityCandidate
{
    /** @param array<string, mixed> $metadata */
    public function __construct(
        public LiquiditySourceType $source,
        public float $price,
        public ?CarbonImmutable $timestamp,
        public array $metadata = [],
    ) {}
}
