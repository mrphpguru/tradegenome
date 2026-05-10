<?php

namespace App\Domain\Media\DTOs;

use Illuminate\Http\UploadedFile;

final class ScreenshotUploadData
{
    public function __construct(
        public readonly int $tradeId,
        public readonly int $userId,
        public readonly UploadedFile $file,
        public readonly ?string $caption = null,
    ) {
    }
}
