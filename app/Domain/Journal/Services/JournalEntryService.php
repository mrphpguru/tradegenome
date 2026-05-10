<?php

namespace App\Domain\Journal\Services;

use App\Domain\Journal\Actions\UpsertJournalEntryAction;
use App\Domain\Journal\DTOs\JournalEntryData;
use App\Domain\Journal\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

final class JournalEntryService
{
    public function __construct(
        private readonly UpsertJournalEntryAction $upsert,
    ) {
    }

    public function save(JournalEntryData $data): JournalEntry
    {
        return DB::transaction(fn (): JournalEntry => ($this->upsert)($data));
    }
}
