<?php

namespace App\Domain\Evidence\Services;

use App\Domain\Evidence\Actions\DeleteEvidenceAction;
use App\Domain\Evidence\Actions\UploadEvidenceAction;
use App\Domain\Evidence\DTOs\EvidenceUploadData;
use App\Domain\Evidence\Models\ExecutionEvidence;
use Illuminate\Support\Facades\DB;

final class EvidenceService
{
    public function __construct(
        private readonly UploadEvidenceAction $upload,
        private readonly DeleteEvidenceAction $delete,
    ) {
    }

    public function upload(EvidenceUploadData $data): ExecutionEvidence
    {
        return DB::transaction(fn (): ExecutionEvidence => ($this->upload)($data));
    }

    public function delete(ExecutionEvidence $evidence): void
    {
        DB::transaction(fn () => ($this->delete)($evidence));
    }
}
