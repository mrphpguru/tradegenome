<?php

namespace App\Domain\BrokerImport\DTOs;

use Carbon\CarbonImmutable;

final readonly class ParsedSymbol
{
    public function __construct(
        public string $underlying,
        public int $strike,
        public string $optType,
        public CarbonImmutable $expiry,
        public string $exchange,
    ) {}
}
