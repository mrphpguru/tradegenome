<?php

namespace App\Domain\Journal\Actions;

use App\Domain\Journal\DTOs\JournalEntryData;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Journal\Repositories\Contracts\JournalEntryRepository;

final class UpsertJournalEntryAction
{
    public function __construct(
        private readonly JournalEntryRepository $entries,
    ) {
    }

    public function __invoke(JournalEntryData $data): JournalEntry
    {
        return $this->entries->upsert($data);
    }
}
