<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler;

use App\Domain\StrategyCompiler\Infra\InMemoryDraftStore;
use App\Domain\StrategyCompiler\Model\Draft;
use App\Domain\StrategyCompiler\StrategyCompilerConsts;
use PHPUnit\Framework\TestCase;

class InMemoryDraftStoreTest extends TestCase
{
    private InMemoryDraftStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = new InMemoryDraftStore;
    }

    public function test_save_and_find_by_id(): void
    {
        $userId = 'user_1';
        $draft = new Draft(
            draftId: 'draft_123',
            userId: $userId,
            state: Draft::STATE_EDITING,
            compilerVersion: StrategyCompilerConsts::COMPILER_VERSION
        );

        $this->store->save($userId, $draft);

        $found = $this->store->findByIdForUser($userId, 'draft_123');
        $this->assertNotNull($found);
        $this->assertSame($draft, $found);

        // Not found for another user
        $this->assertNull($this->store->findByIdForUser('user_2', 'draft_123'));
    }

    public function test_all_for_user(): void
    {
        $user1 = 'user_1';
        $user2 = 'user_2';

        $draft1 = new Draft('d1', $user1);
        $draft2 = new Draft('d2', $user1);
        $draft3 = new Draft('d3', $user2);

        $this->store->save($user1, $draft1);
        $this->store->save($user1, $draft2);
        $this->store->save($user2, $draft3);

        $user1Drafts = $this->store->allForUser($user1);
        $this->assertCount(2, $user1Drafts);
        $this->assertContains($draft1, $user1Drafts);
        $this->assertContains($draft2, $user1Drafts);

        $user2Drafts = $this->store->allForUser($user2);
        $this->assertCount(1, $user2Drafts);
        $this->assertSame($draft3, $user2Drafts[0]);
    }

    public function test_delete(): void
    {
        $userId = 'user_1';
        $draft = new Draft('draft_123', $userId);

        $this->store->save($userId, $draft);
        $this->assertSame(1, $this->store->count());

        $this->store->delete($userId, 'draft_123');

        $this->assertNull($this->store->findByIdForUser($userId, 'draft_123'));
        $this->assertSame(0, $this->store->count());
    }

    public function test_clear_and_count(): void
    {
        $this->store->save('u1', new Draft('d1', 'u1'));
        $this->store->save('u2', new Draft('d2', 'u2'));
        $this->assertSame(2, $this->store->count());

        $this->store->clear();
        $this->assertSame(0, $this->store->count());
    }
}
