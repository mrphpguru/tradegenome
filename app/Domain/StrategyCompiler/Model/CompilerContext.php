<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * CompilerContext carries metadata for compiler execution.
 *
 * Immutable after construction. Contains provenance information for auditability.
 * Available to all compiler passes during execution.
 */
final class CompilerContext
{
    /**
     * @param  string  $userId  The user whose strategy is being compiled
     * @param  string  $draftId  The draft being compiled
     * @param  string  $compilerVersion  The compiler version (e.g., "sc-1.0.0")
     * @param  DateTimeImmutable  $timestamp  When compilation started
     */
    public function __construct(
        private readonly string $userId,
        private readonly string $draftId,
        private readonly string $compilerVersion,
        private readonly DateTimeImmutable $timestamp = new DateTimeImmutable,
    ) {}

    public function userId(): string
    {
        return $this->userId;
    }

    public function draftId(): string
    {
        return $this->draftId;
    }

    public function compilerVersion(): string
    {
        return $this->compilerVersion;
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
            'user_id' => $this->userId,
            'draft_id' => $this->draftId,
            'compiler_version' => $this->compilerVersion,
            'timestamp' => $this->timestamp->format(DateTimeInterface::ATOM),
        ];
    }
}
