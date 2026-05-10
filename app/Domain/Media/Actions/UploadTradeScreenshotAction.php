<?php

namespace App\Domain\Media\Actions;

use App\Domain\Media\DTOs\ScreenshotUploadData;
use App\Domain\Media\Models\TradeScreenshot;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class UploadTradeScreenshotAction
{
    private const DISK = 'public';

    public function __invoke(ScreenshotUploadData $data): TradeScreenshot
    {
        $directory = sprintf('trade-screenshots/%d/%d', $data->userId, $data->tradeId);
        $extension = $data->file->getClientOriginalExtension() ?: $data->file->extension();
        $filename  = Str::uuid()->toString().($extension ? '.'.$extension : '');

        $path = $data->file->storeAs($directory, $filename, self::DISK);

        return TradeScreenshot::create([
            'trade_id'      => $data->tradeId,
            'user_id'       => $data->userId,
            'disk'          => self::DISK,
            'path'          => $path,
            'original_name' => $data->file->getClientOriginalName(),
            'mime_type'     => $data->file->getMimeType() ?? 'application/octet-stream',
            'size_bytes'    => $data->file->getSize() ?: 0,
            'caption'       => $data->caption,
        ]);
    }
}
