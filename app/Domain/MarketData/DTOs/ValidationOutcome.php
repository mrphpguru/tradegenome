<?php

namespace App\Domain\MarketData\DTOs;

/**
 * The realized outcome of a stored commentary signal (MD-3 Phase 4B). Compares the
 * front-future price at the signal vs +30 min and the session close to score whether
 * the bull/bear read was predictive — the substrate for commentary-accuracy analytics.
 */
final readonly class ValidationOutcome
{
    public function __construct(
        public int $captureId,
        public string $date,
        public string $time,
        public string $headline,
        public int $confidence,
        public int $bull,
        public int $bear,
        public int $net,
        public string $expectation, // bull | bear | neutral
        public ?float $priceAt,
        public ?float $ret30,       // % move to +30 min
        public ?float $retClose,    // % move to session close
        public string $result,      // Correct | Incorrect | Flat | Pending | —
    ) {}

    public function scored(): bool
    {
        return in_array($this->result, ['Correct', 'Incorrect'], true);
    }
}
