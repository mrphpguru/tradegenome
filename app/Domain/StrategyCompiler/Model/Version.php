<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Version represents an approved, immutable strategy.
 *
 * A Version is created when a Draft is authorized.
 * Versions are immutable and cannot be modified.
 * Versions are the basis for execution and backtesting.
 */
final class Version
{
    /**
     * @param  string  $versionId  Unique version identifier
     * @param  string  $userId  Owner of the version
     * @param  int  $versionNumber  Version sequence number
     * @param  string  $compilerVersion  Compiler version used to create this version
     * @param  array<SourceRef>  $sourceRefs  Original source references
     * @param  DateTimeImmutable  $approvalTimestamp  When the version was approved
     * @param  string  $approverId  User who approved the version
     * @param  array<string>  $createdDraftIds  Draft IDs that led to this version
     */
    public function __construct(
        private readonly string $versionId,
        private readonly string $userId,
        private readonly int $versionNumber,
        private readonly string $compilerVersion,
        private readonly array $sourceRefs = [],
        private readonly DateTimeImmutable $approvalTimestamp = new DateTimeImmutable,
        private readonly string $approverId = '',
        private readonly array $createdDraftIds = [],
    ) {}

    public function versionId(): string
    {
        return $this->versionId;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function versionNumber(): int
    {
        return $this->versionNumber;
    }

    public function compilerVersion(): string
    {
        return $this->compilerVersion;
    }

    /**
     * @return array<SourceRef>
     */
    public function sourceRefs(): array
    {
        return $this->sourceRefs;
    }

    public function approvalTimestamp(): DateTimeImmutable
    {
        return $this->approvalTimestamp;
    }

    public function approverId(): string
    {
        return $this->approverId;
    }

    /**
     * @return array<string>
     */
    public function createdDraftIds(): array
    {
        return $this->createdDraftIds;
    }

    /**
     * Versions are immutable by design.
     * This method always returns true.
     */
    public function isImmutable(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version_id' => $this->versionId,
            'user_id' => $this->userId,
            'version_number' => $this->versionNumber,
            'compiler_version' => $this->compilerVersion,
            'source_refs' => array_map(fn (SourceRef $ref) => $ref->toArray(), $this->sourceRefs),
            'approval_timestamp' => $this->approvalTimestamp->format(DateTimeInterface::ATOM),
            'approver_id' => $this->approverId,
            'created_draft_ids' => $this->createdDraftIds,
        ];
    }
}
