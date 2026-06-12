<?php

namespace App\Domain\Dataset\DTOs;

/**
 * The answer to a single question — "do we have enough data to proceed?" (Dataset
 * Explorer context, Phase 4). It carries readiness, the observed completeness, and a
 * human reason. It deliberately says nothing about whether a *strategy* is valid: that
 * is a consumer's judgement, not the data layer's.
 */
final readonly class PreconditionResult
{
    public function __construct(
        public bool $ready,
        public float $completeness,
        public string $reason,
    ) {}
}
