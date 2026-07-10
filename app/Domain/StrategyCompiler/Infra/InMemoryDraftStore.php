<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Infra;

use App\Domain\StrategyCompiler\Model\Draft;

/**
 * InMemoryDraftStore provides user-scoped, in-memory storage for Drafts.
 *
 * Drafts from one user are never visible to another.
 * This is a Sprint 1 implementation; later sprints will add database persistence.
 */
final class InMemoryDraftStore
{
    /**
     * Map<userId, Map<draftId, Draft>>
     *
     * @var array<string, array<string, Draft>>
     */
    private array $store = [];

    /**
     * Store a draft in the repository.
     *
     * @param  string  $userId  The owner of the draft
     * @param  Draft  $draft  The draft to store
     */
    public function save(string $userId, Draft $draft): void
    {
        if (! isset($this->store[$userId])) {
            $this->store[$userId] = [];
        }

        $this->store[$userId][$draft->draftId()] = $draft;
    }

    /**
     * Retrieve a draft by ID, user-scoped.
     *
     * @param  string  $userId  The owner of the draft
     * @param  string  $draftId  The draft ID to retrieve
     * @return Draft|null The draft if found and owned by user, null otherwise
     */
    public function findByIdForUser(string $userId, string $draftId): ?Draft
    {
        return $this->store[$userId][$draftId] ?? null;
    }

    /**
     * Get all drafts for a user.
     *
     * @param  string  $userId  The user
     * @return array<Draft> All drafts owned by the user
     */
    public function allForUser(string $userId): array
    {
        return array_values($this->store[$userId] ?? []);
    }

    /**
     * Delete a draft (used when transitioning to Version).
     *
     * @param  string  $userId  The owner of the draft
     * @param  string  $draftId  The draft to delete
     */
    public function delete(string $userId, string $draftId): void
    {
        unset($this->store[$userId][$draftId]);

        // Clean up empty user entries
        if (empty($this->store[$userId])) {
            unset($this->store[$userId]);
        }
    }

    /**
     * Clear all drafts (for testing).
     */
    public function clear(): void
    {
        $this->store = [];
    }

    /**
     * Get count of all drafts (for testing).
     */
    public function count(): int
    {
        $total = 0;
        foreach ($this->store as $userDrafts) {
            $total += count($userDrafts);
        }

        return $total;
    }
}
