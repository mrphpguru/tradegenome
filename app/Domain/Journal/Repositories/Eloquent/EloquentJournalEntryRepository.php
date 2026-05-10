<?php

namespace App\Domain\Journal\Repositories\Eloquent;

use App\Domain\Journal\DTOs\JournalEntryData;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Repositories\Contracts\JournalEntryRepository;

final class EloquentJournalEntryRepository implements JournalEntryRepository
{
    public function findByExecution(int $executionId): ?JournalEntry
    {
        return JournalEntry::query()
            ->where('strategy_execution_id', $executionId)
            ->first();
    }

    public function upsert(JournalEntryData $data): JournalEntry
    {
        $payload = $data->toArray();
        $match   = [];

        if ($payload['strategy_execution_id'] !== null) {
            $match['strategy_execution_id'] = $payload['strategy_execution_id'];
            unset($payload['strategy_execution_id']);
        } elseif ($payload['execution_group_id'] !== null) {
            $match['execution_group_id'] = $payload['execution_group_id'];
            unset($payload['execution_group_id']);
        } else {
            throw new \InvalidArgumentException('Must provide executionId or groupId');
        }

        return JournalEntry::updateOrCreate($match, $payload);
    }
}
