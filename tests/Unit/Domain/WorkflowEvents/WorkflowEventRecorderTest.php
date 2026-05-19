<?php

namespace Tests\Unit\Domain\WorkflowEvents;

use App\Domain\WorkflowEvents\Services\WorkflowEventRecorder;
use PHPUnit\Framework\TestCase;

class WorkflowEventRecorderTest extends TestCase
{
    public function test_unknown_event_type_is_silently_ignored(): void
    {
        $recorder = new WorkflowEventRecorder();

        // No exception even with no Laravel app booted.
        $recorder->record('made.up.event', userId: 1);

        $this->assertTrue(true, 'Recorder must never throw on unknown types.');
    }

    public function test_recorder_does_not_throw_when_storage_unavailable(): void
    {
        // Without a booted DB the underlying create() will throw — but the
        // recorder's contract is to swallow any Throwable from storage.
        $recorder = new WorkflowEventRecorder();

        $recorder->record('execution.opened', userId: 1);

        $this->assertTrue(true, 'Recorder must swallow storage errors.');
    }

    public function test_known_event_types_list_is_intentionally_small(): void
    {
        // If this list grows past ~12 entries, revisit the philosophy in
        // docs/WORKFLOW_INSTRUMENTATION.md before adding more event types.
        $this->assertLessThanOrEqual(12, count(WorkflowEventRecorder::EVENTS));
    }
}
