<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Seeds\Support\DeterministicUuid;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;

final class WorkflowEventFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        User $user,
        string $eventType,
        ?string $subjectType,
        ?int $subjectId,
        ?array $context,
        CarbonImmutable $happenedAt,
        string $scenario,
        string $persona,
        int $sessionOrdinal,
        array $payload = [],
    ): WorkflowEvent {
        $sessionHash = DeterministicUuid::hash($scenario, 'workflow_session', $sessionOrdinal);

        $event = WorkflowEvent::query()->create([
            'user_id'      => $user->id,
            'event_type'   => $eventType,
            'subject_type' => $subjectType,
            'subject_id'   => $subjectId,
            'context'      => $context,
            'session_hash' => $sessionHash,
            'happened_at'  => $happenedAt,
            'created_at'   => $happenedAt,
            'updated_at'   => $happenedAt,
        ]);

        $this->recorder->record($event, $scenario, $persona, $payload, $happenedAt);

        return $event;
    }
}
