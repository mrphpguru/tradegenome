<?php

namespace App\Domain\Execution\DTOs;

use Carbon\CarbonImmutable;

final readonly class ReplayTimelineEvent
{
    public function __construct(
        public string $type,
        public ?CarbonImmutable $occurredAt,
        public string $label,
        public ?string $summary = null,
        public ?string $detail = null,
        public ?string $symbol = null,
        public ?int $executionId = null,
        public ?int $legId = null,
        public ?int $evidenceId = null,
        public ?int $journalId = null,
        public ?int $reviewId = null,
        public ?int $signalId = null,
        public ?string $category = null,
        public string $tone = 'neutral',
        public ?string $quantity = null,
        public ?string $price = null,
        public ?string $pnl = null,
        public ?string $rMultiple = null,
        public bool $isExpandable = false,
    ) {}
}
