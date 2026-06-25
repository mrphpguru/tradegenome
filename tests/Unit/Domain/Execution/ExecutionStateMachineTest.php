<?php

namespace Tests\Unit\Domain\Execution;

use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Exceptions\InvalidExecutionStateTransition;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\StateMachines\ExecutionStateMachine;
use PHPUnit\Framework\TestCase;

class ExecutionStateMachineTest extends TestCase
{
    private ExecutionStateMachine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->machine = new ExecutionStateMachine();
    }

    /**
     * @return array<string, array{0: ExecutionStatus, 1: bool}>
     */
    public static function openCases(): array
    {
        return [
            'planned can open'     => [ExecutionStatus::Planned, true],
            'open cannot reopen'   => [ExecutionStatus::Open, false],
            'closed cannot open'   => [ExecutionStatus::Closed, false],
            'cancelled cannot open'=> [ExecutionStatus::Cancelled, false],
            'abandoned cannot open'=> [ExecutionStatus::Abandoned, false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('openCases')]
    public function test_open_gate(ExecutionStatus $status, bool $allowed): void
    {
        $execution = $this->execution($status);

        if (! $allowed) {
            $this->expectException(InvalidExecutionStateTransition::class);
        }

        $this->machine->assertCanOpen($execution);

        if ($allowed) {
            $this->assertTrue(true); // reached without exception
        }
    }

    public function test_close_only_from_open(): void
    {
        $this->machine->assertCanClose($this->execution(ExecutionStatus::Open));
        $this->assertTrue(true);

        $this->expectException(InvalidExecutionStateTransition::class);
        $this->machine->assertCanClose($this->execution(ExecutionStatus::Planned));
    }

    public function test_add_leg_only_from_open(): void
    {
        $this->machine->assertCanAddLeg($this->execution(ExecutionStatus::Open));
        $this->assertTrue(true);

        $this->expectException(InvalidExecutionStateTransition::class);
        $this->machine->assertCanAddLeg($this->execution(ExecutionStatus::Closed));
    }

    public function test_cancel_only_from_planned(): void
    {
        $this->machine->assertCanCancel($this->execution(ExecutionStatus::Planned));
        $this->assertTrue(true);

        $this->expectException(InvalidExecutionStateTransition::class);
        $this->machine->assertCanCancel($this->execution(ExecutionStatus::Open));
    }

    public function test_abandon_only_from_open(): void
    {
        $this->machine->assertCanAbandon($this->execution(ExecutionStatus::Open));
        $this->assertTrue(true);

        $this->expectException(InvalidExecutionStateTransition::class);
        $this->machine->assertCanAbandon($this->execution(ExecutionStatus::Planned));
    }

    public function test_exception_message_names_verb_and_states(): void
    {
        $execution = $this->execution(ExecutionStatus::Closed);

        try {
            $this->machine->assertCanOpen($execution);
            $this->fail('Expected exception was not thrown.');
        } catch (InvalidExecutionStateTransition $e) {
            $this->assertStringContainsString('open', $e->getMessage());
            $this->assertStringContainsString('closed', $e->getMessage());
            $this->assertStringContainsString('planned', $e->getMessage());
        }
    }

    private function execution(ExecutionStatus $status): StrategyExecution
    {
        $execution = new StrategyExecution();
        $execution->status = $status;
        return $execution;
    }
}
