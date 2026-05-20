<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Journal\Enums\EmotionState;
use App\Domain\Journal\Enums\SetupType;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use Carbon\CarbonImmutable;

final class JournalFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        StrategyExecution $execution,
        CarbonImmutable $createdAt,
        SetupType $setupType,
        int $confidenceRating,
        EmotionState $emotionBefore,
        EmotionState $emotionAfter,
        ?string $executionNotes,
        ?string $mistakes,
        ?string $lessons,
        string $scenario,
        string $persona,
        array $payload = [],
    ): JournalEntry {
        $journal = JournalEntry::query()->create([
            'strategy_execution_id' => $execution->id,
            'setup_type'            => $setupType->value,
            'confidence_rating'     => $confidenceRating,
            'emotion_before'        => $emotionBefore->value,
            'emotion_after'         => $emotionAfter->value,
            'execution_notes'       => $executionNotes,
            'mistakes'              => $mistakes,
            'lessons'               => $lessons,
            'created_at'            => $createdAt,
            'updated_at'            => $createdAt,
        ]);

        $this->recorder->record($journal, $scenario, $persona, $payload, $createdAt);

        return $journal;
    }
}
