<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler;

use App\Domain\StrategyCompiler\Model\AstPatch;
use App\Domain\StrategyCompiler\Model\CompilerContext;
use App\Domain\StrategyCompiler\Model\Draft;
use App\Domain\StrategyCompiler\Model\ExplainTrace;
use App\Domain\StrategyCompiler\Model\SourceRef;
use App\Domain\StrategyCompiler\Model\Version;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class StrategyCompilerModelsTest extends TestCase
{
    public function test_compiler_context(): void
    {
        $now = new DateTimeImmutable;
        $context = new CompilerContext('user_1', 'draft_1', 'sc-1.0.0', $now);

        $this->assertSame('user_1', $context->userId());
        $this->assertSame('draft_1', $context->draftId());
        $this->assertSame('sc-1.0.0', $context->compilerVersion());
        $this->assertSame($now, $context->timestamp());

        $arr = $context->toArray();
        $this->assertSame('user_1', $arr['user_id']);
        $this->assertSame('draft_1', $arr['draft_id']);
        $this->assertSame('sc-1.0.0', $arr['compiler_version']);
        $this->assertSame($now->format(\DateTimeInterface::ATOM), $arr['timestamp']);
    }

    public function test_source_ref(): void
    {
        $ref = new SourceRef('test.pine', 12, 34, 'close > open');

        $this->assertSame('test.pine', $ref->file());
        $this->assertSame(12, $ref->line());
        $this->assertSame(34, $ref->column());
        $this->assertSame('close > open', $ref->source());

        $arr = $ref->toArray();
        $this->assertSame('test.pine', $arr['file']);
        $this->assertSame(12, $arr['line']);
        $this->assertSame(34, $arr['column']);
        $this->assertSame('close > open', $arr['source']);
    }

    public function test_ast_patch(): void
    {
        $now = new DateTimeImmutable;
        $patch = new AstPatch('rules[0]', 'replace', 'newValue', $now, 'user_1');

        $this->assertSame('rules[0]', $patch->path());
        $this->assertSame('replace', $patch->operation());
        $this->assertSame('newValue', $patch->value());
        $this->assertSame($now, $patch->timestamp());
        $this->assertSame('user_1', $patch->editor());

        $arr = $patch->toArray();
        $this->assertSame('rules[0]', $arr['path']);
        $this->assertSame('replace', $arr['operation']);
        $this->assertSame('newValue', $arr['value']);
        $this->assertSame($now->format(\DateTimeInterface::ATOM), $arr['timestamp']);
        $this->assertSame('user_1', $arr['editor']);
    }

    public function test_ast_patch_validation(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid operation: invalid_op');

        new AstPatch('rules[0]', 'invalid_op', 'val');
    }

    public function test_explain_trace(): void
    {
        $now = new DateTimeImmutable;
        $traceData = ['key' => 'value'];
        $trace = new ExplainTrace('draft_123', $traceData, $now);

        $this->assertSame('draft_123', $trace->draftId());
        $this->assertSame($traceData, $trace->trace());
        $this->assertSame($now, $trace->timestamp());

        $arr = $trace->toArray();
        $this->assertSame('draft_123', $arr['draft_id']);
        $this->assertSame($traceData, $arr['trace']);
        $this->assertSame($now->format(\DateTimeInterface::ATOM), $arr['timestamp']);
    }

    public function test_version(): void
    {
        $now = new DateTimeImmutable;
        $refs = [new SourceRef('t.pine', 1, 1)];
        $version = new Version('v_1', 'u_1', 2, 'sc-1.0.0', $refs, $now, 'u_1', ['d_1']);

        $this->assertSame('v_1', $version->versionId());
        $this->assertSame('u_1', $version->userId());
        $this->assertSame(2, $version->versionNumber());
        $this->assertSame('sc-1.0.0', $version->compilerVersion());
        $this->assertSame($refs, $version->sourceRefs());
        $this->assertSame($now, $version->approvalTimestamp());
        $this->assertSame('u_1', $version->approverId());
        $this->assertSame(['d_1'], $version->createdDraftIds());
        $this->assertTrue($version->isImmutable());

        $arr = $version->toArray();
        $this->assertSame('v_1', $arr['version_id']);
        $this->assertSame('u_1', $arr['user_id']);
        $this->assertSame(2, $arr['version_number']);
        $this->assertSame('sc-1.0.0', $arr['compiler_version']);
        $this->assertCount(1, $arr['source_refs']);
        $this->assertSame($now->format(\DateTimeInterface::ATOM), $arr['approval_timestamp']);
        $this->assertSame('u_1', $arr['approver_id']);
        $this->assertSame(['d_1'], $arr['created_draft_ids']);
    }

    public function test_draft_lifecycle(): void
    {
        $draft = new Draft('d_1', 'u_1', Draft::STATE_EDITING, 'sc-1.0.0');

        $this->assertSame('d_1', $draft->draftId());
        $this->assertSame('u_1', $draft->userId());
        $this->assertSame(Draft::STATE_EDITING, $draft->state());
        $this->assertSame('sc-1.0.0', $draft->compilerVersion());
        $this->assertTrue($draft->isEditable());

        // Update patches
        $patch1 = new AstPatch('r1', 'replace', 'v1');
        $updatedDraft = $draft->applyPatches([$patch1], 'editor_1');

        $this->assertNotSame($draft, $updatedDraft);
        $this->assertCount(0, $draft->patches());
        $this->assertCount(1, $updatedDraft->patches());
        $this->assertSame('editor_1', $updatedDraft->editorId());
        $this->assertTrue($updatedDraft->isEditable());

        // Transition to pending review
        $reviewDraft = $updatedDraft->transitionToPendingReview();
        $this->assertFalse($reviewDraft->isEditable());
        $this->assertSame(Draft::STATE_PENDING_REVIEW, $reviewDraft->state());

        // Cannot patch non-editable draft
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot patch a draft that is not in EDITING state');
        $reviewDraft->applyPatches([$patch1], 'editor_1');
    }

    public function test_draft_invalid_transitions(): void
    {
        $draft = new Draft('d_1', 'u_1', Draft::STATE_EDITING);

        // Cannot transition directly to approved from editing
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Can only transition to approved from pending_review state');
        $draft->transitionToApproved();
    }

    public function test_draft_transition_to_pending_review_fails_when_not_editing(): void
    {
        $draft = new Draft('d_1', 'u_1', Draft::STATE_APPROVED);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Can only transition to pending_review from editing state');
        $draft->transitionToPendingReview();
    }
}
