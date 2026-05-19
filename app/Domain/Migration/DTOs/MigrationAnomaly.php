<?php

namespace App\Domain\Migration\DTOs;

use App\Domain\Migration\Enums\AnomalyKind;

/**
 * One flagged data-quality issue on one legacy trade. Anomalies surface
 * during dry-run; their presence halts migration until resolved.
 */
final readonly class MigrationAnomaly
{
    public function __construct(
        public AnomalyKind $kind,
        public string $detail,
    ) {
    }
}
