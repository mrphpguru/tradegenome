<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Contracts;

use App\Domain\StrategyCompiler\Model\AstPatch;
use App\Domain\StrategyCompiler\Model\Draft;
use App\Domain\StrategyCompiler\Model\ExplainTrace;
use App\Domain\StrategyCompiler\Model\SourceRef;
use App\Domain\StrategyCompiler\Model\Version;

/**
 * CompilerHost is the core facade for all compiler operations.
 *
 * All compiler passes, validation, and lifecycle orchestration flow through this interface.
 * The interface is read-only and deterministic: same input always produces same output.
 *
 * User isolation is enforced: drafts from one user are never visible to another.
 */
interface CompilerHost
{
    /**
     * Propose a new Draft for a strategy.
     *
     * Creates a new Draft in EDITING state with a unique draft_id and compiler_version.
     * SourceRefs are preserved for auditability.
     *
     * @param  string  $userId  The user proposing the draft
     * @param  array<SourceRef>  $sourceRefs  Source code references (file, line, column)
     * @return Draft A new, editable Draft
     */
    public function proposeDraft(string $userId, array $sourceRefs): Draft;

    /**
     * Retrieve an existing Draft by ID.
     *
     * Returns null if the Draft does not exist or does not belong to the user.
     * Idempotent: calling multiple times returns the same Draft object.
     *
     * @param  string  $userId  The user retrieving the draft
     * @param  string  $draftId  The draft to retrieve
     * @return Draft|null The Draft if it exists and belongs to the user, null otherwise
     */
    public function getDraft(string $userId, string $draftId): ?Draft;

    /**
     * Update a Draft with AST patches.
     *
     * Applies patches to the Draft's AST. Draft must be in EDITING state.
     * Patches are validated before applying (basic sanity checks).
     * Returns a new Draft with patches applied (immutable update pattern).
     *
     * @param  string  $userId  The user updating the draft
     * @param  string  $draftId  The draft to update
     * @param  array<AstPatch>  $patches  Patches to apply
     * @return Draft The updated Draft (same draft_id, new state)
     *
     * @throws \InvalidArgumentException if patches are invalid
     * @throws \RuntimeException if Draft is not in EDITING state
     */
    public function updateDraft(string $userId, string $draftId, array $patches): Draft;

    /**
     * Authorize (approve) a Draft, converting it to an immutable Version.
     *
     * Transitions a Draft from EDITING → PENDING_REVIEW → APPROVED, producing an immutable Version.
     * Version is the canonical approved strategy and cannot be modified.
     *
     * @param  string  $userId  The user authorizing the draft
     * @param  string  $draftId  The draft to authorize
     * @return Version The authorized, immutable Version
     *
     * @throws \RuntimeException if Draft is not in correct state
     * @throws \RuntimeException if validation fails
     */
    public function authorizeDraft(string $userId, string $draftId): Version;

    /**
     * Get an explanation/trace for a Draft.
     *
     * Returns an ExplainTrace showing provenance, pass execution history, and decision justifications.
     * Used for auditability and debugging.
     *
     * @param  string  $userId  The user requesting the trace
     * @param  string  $draftId  The draft to explain
     * @return ExplainTrace The audit trail
     */
    public function explainDraft(string $userId, string $draftId): ExplainTrace;
}
