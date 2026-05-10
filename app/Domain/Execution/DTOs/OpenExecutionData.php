<?php

namespace App\Domain\Execution\DTOs;

use Carbon\CarbonImmutable;

/**
 * Data for filling the first leg of a planned execution.
 *
 * Side and kind are derived by OpenExecutionAction:
 *   - kind = Entry (always, by definition)
 *   - side = Long execution → Buy ; Short execution → Sell
 *
 * Hence neither belongs in the DTO — caller would have to keep them in sync.
 */
final class OpenExecutionData
{
    public function __construct(
        public readonly string $quantity,
        public readonly string $price,
        public readonly CarbonImmutable $executedAt,
        public readonly ?string $fees = null,
        public readonly ?string $brokerOrderId = null,
        public readonly ?string $notes = null,
    ) {
    }
}
