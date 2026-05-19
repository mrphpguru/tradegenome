<?php

namespace Tests\Feature\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\WorkflowEventsInPeriod;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkflowEventsInPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_returns_events_inside_period(): void
    {
        $inside = $this->event('execution.closed', '2026-05-10 10:00:00');
        $this->event('execution.closed', '2026-04-25 10:00:00'); // before
        $this->event('execution.closed', '2026-06-05 10:00:00'); // after

        $result = (new WorkflowEventsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($inside->id, $result->first()->id);
    }

    public function test_event_type_filter(): void
    {
        $closed   = $this->event('execution.closed',  '2026-05-10 10:00:00');
        $opened   = $this->event('execution.opened',  '2026-05-11 10:00:00');
        $journal  = $this->event('journal.saved',     '2026-05-12 10:00:00');

        $result = (new WorkflowEventsInPeriod)->run(
            $this->may2026Period,
            new Scope($this->user->id),
            eventType: 'execution.closed',
        );

        $this->assertCount(1, $result);
        $this->assertSame($closed->id, $result->first()->id);
    }

    public function test_excludes_other_users(): void
    {
        $other = User::factory()->create();
        $this->event('execution.closed', '2026-05-10 10:00:00', user: $other);
        $mine = $this->event('execution.closed', '2026-05-11 10:00:00');

        $result = (new WorkflowEventsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($mine->id, $result->first()->id);
    }

    private function event(string $type, string $happenedAt, ?User $user = null): WorkflowEvent
    {
        return WorkflowEvent::create([
            'user_id'      => ($user ?? $this->user)->id,
            'event_type'   => $type,
            'subject_type' => null,
            'subject_id'   => null,
            'context'      => [],
            'session_hash' => str_repeat('a', 64),
            'happened_at'  => CarbonImmutable::parse($happenedAt, 'UTC'),
        ]);
    }
}
