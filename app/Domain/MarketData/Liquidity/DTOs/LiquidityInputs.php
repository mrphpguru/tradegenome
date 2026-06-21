<?php

namespace App\Domain\MarketData\Liquidity\DTOs;

use App\Domain\MarketData\Enums\Timeframe;
use App\Domain\MarketData\Liquidity\Enums\LiquidityCategory;
use App\Domain\MarketData\Liquidity\Enums\LiquiditySourceType;
use Carbon\CarbonImmutable;

/**
 * LE-1A Step 2 · the single aggregation layer for ALL raw liquidity candidates. Holds
 * the moment's factual context (current price + ATR normalization base) and the flat,
 * deterministically-ordered list of candidates from every enabled source. No scoring,
 * ranking, confluence, or filtering happens here — that is later steps; this is purely
 * "what levels exist and where".
 *
 * @param array<int, LiquidityCandidate> $candidates
 */
final readonly class LiquidityInputs
{
    /** @param array<int, LiquidityCandidate> $candidates */
    public function __construct(
        public string $instrument,
        public CarbonImmutable $asOf,
        public Timeframe $timeframe,
        public float $currentPrice,
        public float $atr,
        public array $candidates,
    ) {}

    /** @return array<int, LiquidityCandidate> */
    public function forSource(LiquiditySourceType $source): array
    {
        return array_values(array_filter($this->candidates, static fn (LiquidityCandidate $c) => $c->source === $source));
    }

    public function count(): int
    {
        return count($this->candidates);
    }

    /** True when any candidate came from an option-chain (Derivative) source. */
    public function hasChainCandidates(): bool
    {
        foreach ($this->candidates as $candidate) {
            if ($candidate->source->category() === LiquidityCategory::Derivative) {
                return true;
            }
        }

        return false;
    }
}
