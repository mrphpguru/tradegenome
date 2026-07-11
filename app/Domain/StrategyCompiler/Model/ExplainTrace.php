<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * ExplainTrace represents an explanation of compiler decisions.
 *
 * This is a stub for Sprint 1. Full tracing is implemented in SC-ENG-021+.
 */
final class ExplainTrace
{
    /**
     * @param  string  $draftId  The draft being explained
     * @param  array<mixed>  $trace  Trace data (stub)
     * @param  DateTimeImmutable  $timestamp  When trace was generated
     */
    public function __construct(
        private readonly string $draftId,
        private readonly array $trace = [],
        private readonly DateTimeImmutable $timestamp = new DateTimeImmutable,
    ) {}

    public function draftId(): string
    {
        return $this->draftId;
    }

    /**
     * @return array<mixed>
     */
    public function trace(): array
    {
        return $this->trace;
    }

    public function timestamp(): DateTimeImmutable
    {
        return $this->timestamp;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'draft_id' => $this->draftId,
            'trace' => $this->trace,
            'timestamp' => $this->timestamp->format(DateTimeInterface::ATOM),
        ];
    }
}
