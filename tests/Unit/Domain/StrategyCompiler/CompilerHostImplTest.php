<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler;

use App\Domain\StrategyCompiler\Compiler\CompilerHostImpl;
use App\Domain\StrategyCompiler\Infra\InMemoryDraftStore;
use App\Domain\StrategyCompiler\Model\AstPatch;
use App\Domain\StrategyCompiler\Model\Draft;
use App\Domain\StrategyCompiler\Model\SourceRef;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CompilerHostImplTest extends TestCase
{
    private InMemoryDraftStore $draftStore;

    private CompilerHostImpl $compilerHost;

    protected function setUp(): void
    {
        parent::setUp();
        $this->draftStore = new InMemoryDraftStore;
        $this->compilerHost = new CompilerHostImpl($this->draftStore);
    }

    public function test_user_isolation(): void
    {
        $userA = 'user_a';
        $userB = 'user_b';

        $draftA = $this->compilerHost->proposeDraft($userA, []);

        // Draft A should be retrievable by User A
        $retrievedA = $this->compilerHost->getDraft($userA, $draftA->draftId());
        $this->assertNotNull($retrievedA);
        $this->assertSame($draftA->draftId(), $retrievedA->draftId());

        // Draft A should not be visible to User B
        $retrievedB = $this->compilerHost->getDraft($userB, $draftA->draftId());
        $this->assertNull($retrievedB);
    }

    public function test_compiler_version_is_consistently_set(): void
    {
        $userId = 'user_123';
        $draft = $this->compilerHost->proposeDraft($userId, []);

        $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $draft->compilerVersion());

        $version = $this->compilerHost->authorizeDraft($userId, $draft->draftId());
        $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $version->compilerVersion());
    }

    public function test_draft_creation_preserves_source_refs(): void
    {
        $userId = 'user_123';
        $refs = [
            new SourceRef('strategy.pine', 10, 5, 'study("My Strategy")'),
            new SourceRef('strategy.pine', 15, 8, 'buy = crossover(sma1, sma2)'),
        ];

        $draft = $this->compilerHost->proposeDraft($userId, $refs);

        $this->assertStringStartsWith('draft_', $draft->draftId());
        $this->assertCount(2, $draft->sourceRefs());
        $this->assertSame('strategy.pine', $draft->sourceRefs()[0]->file());
        $this->assertSame(10, $draft->sourceRefs()[0]->line());
        $this->assertSame(5, $draft->sourceRefs()[0]->column());
        $this->assertSame('study("My Strategy")', $draft->sourceRefs()[0]->source());
    }

    public function test_draft_cannot_be_modified_after_authorization(): void
    {
        $userId = 'user_123';
        $draft = $this->compilerHost->proposeDraft($userId, []);

        $this->compilerHost->authorizeDraft($userId, $draft->draftId());

        // Since it is cleaned up/deleted on authorization:
        // Trying to update it throws RuntimeException (Draft not found)
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Draft not found: {$draft->draftId()}");

        $patches = [new AstPatch('rules[0]', 'replace', 'newValue', new \DateTimeImmutable, $userId)];
        $this->compilerHost->updateDraft($userId, $draft->draftId(), $patches);
    }

    public function test_authorize_draft_throws_exception_if_draft_is_already_authorized(): void
    {
        $userId = 'user_123';
        $draft = $this->compilerHost->proposeDraft($userId, []);

        $this->compilerHost->authorizeDraft($userId, $draft->draftId());

        // Second authorization attempt will fail because the draft was cleaned up
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Draft not found: {$draft->draftId()}");

        $this->compilerHost->authorizeDraft($userId, $draft->draftId());
    }

    public function test_get_draft_idempotency(): void
    {
        $userId = 'user_123';
        $draft = $this->compilerHost->proposeDraft($userId, []);

        $retrieved1 = $this->compilerHost->getDraft($userId, $draft->draftId());
        $retrieved2 = $this->compilerHost->getDraft($userId, $draft->draftId());

        $this->assertSame($retrieved1, $retrieved2);
    }

    public function test_update_draft_with_no_patches_returns_unchanged_draft(): void
    {
        $userId = 'user_123';
        $draft = $this->compilerHost->proposeDraft($userId, []);

        $updated = $this->compilerHost->updateDraft($userId, $draft->draftId(), []);

        $this->assertSame($draft->draftId(), $updated->draftId());
        $this->assertCount(0, $updated->patches());
    }

    public function test_explain_draft(): void
    {
        $userId = 'user_123';
        $draft = $this->compilerHost->proposeDraft($userId, []);

        $trace = $this->compilerHost->explainDraft($userId, $draft->draftId());

        $this->assertSame($draft->draftId(), $trace->draftId());
        $this->assertSame(Draft::STATE_EDITING, $trace->trace()['state']);
    }

    public function test_100_runs_determinism(): void
    {
        $userId = 'user_123';
        $refs = [new SourceRef('strategy.pine', 1, 1, 'study("Test")')];
        $patches = [
            new AstPatch('rules[0]', 'replace', 'val1', new \DateTimeImmutable, $userId),
            new AstPatch('rules[1]', 'insert', 'val2', new \DateTimeImmutable, $userId),
        ];

        for ($i = 0; $i < 100; $i++) {
            $this->draftStore->clear();

            $draft = $this->compilerHost->proposeDraft($userId, $refs);
            $this->assertSame(Draft::STATE_EDITING, $draft->state());

            $updated = $this->compilerHost->updateDraft($userId, $draft->draftId(), $patches);
            $this->assertCount(2, $updated->patches());

            $version = $this->compilerHost->authorizeDraft($userId, $draft->draftId());

            $this->assertSame($userId, $version->userId());
            $this->assertSame(1, $version->versionNumber());
            $this->assertSame(StrategyCompilerConsts::COMPILER_VERSION, $version->compilerVersion());
            $this->assertSame([$draft->draftId()], $version->createdDraftIds());
            $this->assertNull($this->compilerHost->getDraft($userId, $draft->draftId()));
        }
    }
}
