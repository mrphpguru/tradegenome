<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Trades\Enums\Market;

/**
 * Filter envelope for every analytics query and report.
 *
 * `userId` is required; everything else is an optional narrowing filter.
 * Reports MUST scope by `userId` — cross-user analytics do not exist by
 * design (see docs/PRODUCT_VISION.md §1, single-tenant invariant).
 */
final readonly class Scope
{
    public function __construct(
        public int $userId,
        public ?int $strategyId = null,
        public ?int $strategyVersionId = null,
        public ?string $symbol = null,
        public ?Market $market = null,
        public ?ExecutionEnvironment $environment = null,
    ) {
    }
}
