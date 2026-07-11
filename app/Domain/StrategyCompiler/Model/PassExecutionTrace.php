<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * PassExecutionTrace is the JSON-serializable audit record of one pass run.
 *
 * Records identity (name, phase, priority), timing (started/ended), and the
 * volume of work (mutation + error counts). The PassRunner collects these in
 * execution order to show the deterministic order of a full run.
 *
 * Timing fields are for audit/debug only and are intentionally excluded from
 * determinism comparisons (wall-clock is not part of the compiler contract).
 */
final class PassExecutionTrace
{
    public function __construct(
        private readonly string $passName,
        private readonly PassPhase $phase,
        private readonly int $priority,
        private readonly DateTimeImmutable $startedAt,
        private readonly DateTimeImmutable $endedAt,
        private readonly int $mutationCount,
        private readonly int $errorCount,
    ) {}

    public function passName(): string
    {
        return $this->passName;
    }

    public function phase(): PassPhase
    {
        return $this->phase;
    }

    public function priority(): int
    {
        return $this->priority;
    }

    public function startedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function endedAt(): DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function mutationCount(): int
    {
        return $this->mutationCount;
    }

    public function errorCount(): int
    {
        return $this->errorCount;
    }

    /**
     * Elapsed wall-clock time in microseconds. Audit/debug only.
     */
    public function durationMicros(): int
    {
        return (int) round(
            ((float) $this->endedAt->format('U.u') - (float) $this->startedAt->format('U.u')) * 1_000_000
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'pass_name' => $this->passName,
            'phase' => $this->phase->value,
            'priority' => $this->priority,
            'started_at' => $this->startedAt->format(DateTimeInterface::ATOM),
            'ended_at' => $this->endedAt->format(DateTimeInterface::ATOM),
            'duration_micros' => $this->durationMicros(),
            'mutation_count' => $this->mutationCount,
            'error_count' => $this->errorCount,
        ];
    }
}
