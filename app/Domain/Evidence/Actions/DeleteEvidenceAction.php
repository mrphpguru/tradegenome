<?php

namespace App\Domain\Evidence\Actions;

use App\Domain\Evidence\Models\ExecutionEvidence;
use Illuminate\Support\Facades\Storage;

final class DeleteEvidenceAction
{
    public function __invoke(ExecutionEvidence $evidence): void
    {
        Storage::disk($evidence->disk)->delete($evidence->path);
        $evidence->delete();
    }
}
