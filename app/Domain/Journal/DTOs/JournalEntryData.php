<?php

namespace App\Domain\Journal\DTOs;

use App\Domain\Journal\Enums\EmotionState;
use App\Domain\Journal\Enums\SetupType;

final class JournalEntryData
{
    public function __construct(
        public readonly ?int $executionId = null,
        public readonly ?int $groupId = null,
        public readonly ?SetupType $setupType = null,
        public readonly ?int $confidenceRating = null,
        public readonly ?EmotionState $emotionBefore = null,
        public readonly ?EmotionState $emotionAfter = null,
        public readonly ?string $executionNotes = null,
        public readonly ?string $mistakes = null,
        public readonly ?string $lessons = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'strategy_execution_id' => $this->executionId,
            'execution_group_id'    => $this->groupId,
            'setup_type'            => $this->setupType?->value,
            'confidence_rating'     => $this->confidenceRating,
            'emotion_before'        => $this->emotionBefore?->value,
            'emotion_after'         => $this->emotionAfter?->value,
            'execution_notes'       => $this->executionNotes,
            'mistakes'              => $this->mistakes,
            'lessons'               => $this->lessons,
        ];
    }
}
