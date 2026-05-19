<?php

namespace App\Domain\Evidence\Actions;

use App\Domain\Evidence\DTOs\EvidenceUploadData;
use App\Domain\Evidence\Models\ExecutionEvidence;
use Illuminate\Support\Str;

final class UploadEvidenceAction
{
    private const DISK = 'local';

    public function __invoke(EvidenceUploadData $data): ExecutionEvidence
    {
        $directory = sprintf('evidence/%d/%d', $data->userId, $data->executionId);
        $extension = $data->file->getClientOriginalExtension() ?: $data->file->extension();
        $filename  = (string) Str::ulid().($extension ? '.'.$extension : '');

        $path = $data->file->storeAs($directory, $filename, self::DISK);

        return ExecutionEvidence::create([
            'user_id'               => $data->userId,
            'strategy_execution_id' => $data->executionId,
            'trade_leg_id'          => $data->tradeLegId,
            'category'              => $data->category->value,
            'disk'                  => self::DISK,
            'path'                  => $path,
            'original_name'         => $data->file->getClientOriginalName(),
            'mime_type'             => $data->file->getMimeType() ?? 'application/octet-stream',
            'size_bytes'            => $data->file->getSize() ?: 0,
            'caption'               => $data->caption,
            'captured_at'           => $data->capturedAt,
        ]);
    }
}
