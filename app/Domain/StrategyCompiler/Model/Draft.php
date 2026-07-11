<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

use DateTimeImmutable;
use DateTimeInterface;
use RuntimeException;

/**
 * Draft represents a mutable strategy in progress.
 *
 * A Draft starts in EDITING state and can be modified.
 * Once approved (authorized), it becomes immutable as a Version.
 * Drafts are user-scoped: only the owner can access them.
 */
final class Draft
{
    public const STATE_EDITING = 'editing';

    public const STATE_PENDING_REVIEW = 'pending_review';

    public const STATE_APPROVED = 'approved';

    /**
     * @param  string  $draftId  Unique draft identifier
     * @param  string  $userId  Owner of the draft
     * @param  string  $state  Current state (editing | pending_review | approved)
     * @param  string  $compilerVersion  Compiler version for this draft
     * @param  array<SourceRef>  $sourceRefs  Source code references
     * @param  array<AstPatch>  $patches  Applied patches
     * @param  DateTimeImmutable  $createdAt  When the draft was created
     * @param  DateTimeImmutable  $updatedAt  When the draft was last modified
     * @param  string|null  $editorId  User who last edited
     */
    public function __construct(
        private readonly string $draftId,
        private readonly string $userId,
        private string $state = self::STATE_EDITING,
        private readonly string $compilerVersion = '',
        private array $sourceRefs = [],
        private array $patches = [],
        private readonly DateTimeImmutable $createdAt = new DateTimeImmutable,
        private DateTimeImmutable $updatedAt = new DateTimeImmutable,
        private ?string $editorId = null,
    ) {}

    public function draftId(): string
    {
        return $this->draftId;
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function state(): string
    {
        return $this->state;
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

    /**
     * @return array<AstPatch>
     */
    public function patches(): array
    {
        return $this->patches;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function editorId(): ?string
    {
        return $this->editorId;
    }

    /**
     * Check if this draft is in editing state.
     */
    public function isEditable(): bool
    {
        return $this->state === self::STATE_EDITING;
    }

    /**
     * Apply patches to this draft.
     *
     * @param  array<AstPatch>  $patches
     * @return self A new Draft with patches applied
     *
     * @throws RuntimeException if draft is not editable
     */
    public function applyPatches(array $patches, string $editorId): self
    {
        if (! $this->isEditable()) {
            throw new RuntimeException('Cannot patch a draft that is not in EDITING state');
        }

        $newDraft = clone $this;
        $newDraft->patches = array_merge($this->patches, $patches);
        $newDraft->updatedAt = new DateTimeImmutable;
        $newDraft->editorId = $editorId;

        return $newDraft;
    }

    /**
     * Transition draft to pending review state.
     */
    public function transitionToPendingReview(): self
    {
        if ($this->state !== self::STATE_EDITING) {
            throw new RuntimeException('Can only transition to pending_review from editing state');
        }

        $newDraft = clone $this;
        $newDraft->state = self::STATE_PENDING_REVIEW;
        $newDraft->updatedAt = new DateTimeImmutable;

        return $newDraft;
    }

    /**
     * Transition draft to approved state.
     */
    public function transitionToApproved(): self
    {
        if ($this->state !== self::STATE_PENDING_REVIEW) {
            throw new RuntimeException('Can only transition to approved from pending_review state');
        }

        $newDraft = clone $this;
        $newDraft->state = self::STATE_APPROVED;
        $newDraft->updatedAt = new DateTimeImmutable;

        return $newDraft;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'draft_id' => $this->draftId,
            'user_id' => $this->userId,
            'state' => $this->state,
            'compiler_version' => $this->compilerVersion,
            'source_refs' => array_map(fn (SourceRef $ref) => $ref->toArray(), $this->sourceRefs),
            'patches_count' => count($this->patches),
            'created_at' => $this->createdAt->format(DateTimeInterface::ATOM),
            'updated_at' => $this->updatedAt->format(DateTimeInterface::ATOM),
            'editor_id' => $this->editorId,
        ];
    }
}
