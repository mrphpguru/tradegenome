<?php

namespace App\Domain\Preparation\DTOs;

use App\Domain\Preparation\Enums\ScenarioType;

final readonly class ScenarioData
{
    public function __construct(
        public int $tradePlanId,
        public int $userId,
        public ScenarioType $type,
        public ?string $conditions = null,
        public ?string $entry = null,
        public ?string $stop = null,
        public ?string $target = null,
        public ?string $plannedQuantity = null,
        public ?string $notes = null,
        public int $sortOrder = 0,
    ) {
    }

    public function toArray(): array
    {
        return [
            'trade_plan_id'    => $this->tradePlanId,
            'user_id'          => $this->userId,
            'type'             => $this->type,
            'conditions'       => $this->conditions,
            'entry'            => $this->entry,
            'stop'             => $this->stop,
            'target'           => $this->target,
            'planned_quantity' => $this->plannedQuantity,
            'notes'            => $this->notes,
            'sort_order'       => $this->sortOrder,
        ];
    }
}
