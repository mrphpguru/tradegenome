<?php

namespace App\Domain\BrokerImport\DTOs;

use App\Domain\Execution\Enums\LegSide;

/**
 * An instrument whose fills did not net to zero within the note — a
 * position carried beyond the session. Not importable as a closed
 * execution (IMP-1 materializes closed positions only); surfaced so the
 * compose UI can show a notice rather than dropping it silently
 * (docs/IMP-2 §9).
 */
final readonly class CarryForwardPosition
{
    public function __construct(
        public string $instrument,
        public int $netQuantity,
        public LegSide $side,
    ) {
    }
}
