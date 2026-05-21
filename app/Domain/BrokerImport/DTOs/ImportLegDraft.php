<?php

namespace App\Domain\BrokerImport\DTOs;

use App\Domain\Execution\Enums\Direction;

final readonly class ImportLegDraft
{
    public function __construct(
        public NormalizedRow $row,
        public Direction $direction,
    ) {}
}
