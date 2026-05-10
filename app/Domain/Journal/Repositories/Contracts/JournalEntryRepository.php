<?php

namespace App\Domain\Journal\Repositories\Contracts;

use App\Domain\Journal\DTOs\JournalEntryData;
use App\Domain\Journal\Models\JournalEntry;

interface JournalEntryRepository
{
    public function findByExecution(int $executionId): ?JournalEntry;

    public function upsert(JournalEntryData $data): JournalEntry;
}
