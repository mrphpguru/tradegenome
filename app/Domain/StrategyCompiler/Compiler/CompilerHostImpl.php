<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Compiler;

use App\Domain\StrategyCompiler\Contracts\CompilerHost;
use App\Domain\StrategyCompiler\Infra\InMemoryDraftStore;
use App\Domain\StrategyCompiler\Model\AstPatch;
use App\Domain\StrategyCompiler\Model\Draft;
use App\Domain\StrategyCompiler\Model\ExplainTrace;
use App\Domain\StrategyCompiler\Model\Version;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use App\Domain\StrategyCompiler\Util\IdGenerator;
use DateTimeImmutable;
use DateTimeInterface;
use RuntimeException;

/**
 * CompilerHostImpl is the core facade for all compiler operations.
 *
 * Enforces user isolation, determinism, and immutability constraints.
 */
final class CompilerHostImpl implements CompilerHost
{
    public function __construct(
        private readonly InMemoryDraftStore $draftStore,
    ) {}

    public function proposeDraft(string $userId, array $sourceRefs): Draft
    {
        $draftId = IdGenerator::draftId();

        $draft = new Draft(
            draftId: $draftId,
            userId: $userId,
            state: Draft::STATE_EDITING,
            compilerVersion: StrategyCompilerConsts::COMPILER_VERSION,
            sourceRefs: $sourceRefs,
            patches: [],
            createdAt: new DateTimeImmutable,
            updatedAt: new DateTimeImmutable,
        );

        $this->draftStore->save($userId, $draft);

        return $draft;
    }

    public function getDraft(string $userId, string $draftId): ?Draft
    {
        return $this->draftStore->findByIdForUser($userId, $draftId);
    }

    public function updateDraft(string $userId, string $draftId, array $patches): Draft
    {
        $draft = $this->getDraft($userId, $draftId);

        if ($draft === null) {
            throw new RuntimeException("Draft not found: {$draftId}");
        }

        // Validate patches before applying
        foreach ($patches as $patch) {
            if (! ($patch instanceof AstPatch)) {
                throw new \InvalidArgumentException('All patches must be AstPatch instances');
            }

            // Basic sanity checks
            if (empty($patch->path())) {
                throw new \InvalidArgumentException('Patch path cannot be empty');
            }

            if (! in_array($patch->operation(), ['replace', 'insert', 'delete'], true)) {
                throw new \InvalidArgumentException("Invalid operation: {$patch->operation()}");
            }
        }

        $updatedDraft = $draft->applyPatches($patches, $userId);
        $this->draftStore->save($userId, $updatedDraft);

        return $updatedDraft;
    }

    public function authorizeDraft(string $userId, string $draftId): Version
    {
        $draft = $this->getDraft($userId, $draftId);

        if ($draft === null) {
            throw new RuntimeException("Draft not found: {$draftId}");
        }

        // Transition draft through approval states
        $reviewDraft = $draft->transitionToPendingReview();
        $approvedDraft = $reviewDraft->transitionToApproved();

        // Create version from approved draft
        $version = new Version(
            versionId: IdGenerator::versionId(),
            userId: $userId,
            versionNumber: 1,
            compilerVersion: $draft->compilerVersion(),
            sourceRefs: $draft->sourceRefs(),
            approvalTimestamp: new DateTimeImmutable,
            approverId: $userId,
            createdDraftIds: [$draftId],
        );

        // Clean up on Draft->Version transition
        $this->draftStore->delete($userId, $draftId);

        return $version;
    }

    public function explainDraft(string $userId, string $draftId): ExplainTrace
    {
        $draft = $this->getDraft($userId, $draftId);

        if ($draft === null) {
            throw new RuntimeException("Draft not found: {$draftId}");
        }

        // Stub trace for Sprint 1
        return new ExplainTrace(
            draftId: $draftId,
            trace: [
                'draft_id' => $draftId,
                'user_id' => $userId,
                'state' => $draft->state(),
                'patches_count' => count($draft->patches()),
                'created_at' => $draft->createdAt()->format(DateTimeInterface::ATOM),
                'updated_at' => $draft->updatedAt()->format(DateTimeInterface::ATOM),
            ],
        );
    }
}
