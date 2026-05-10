<?php

namespace App\Domain\Media\Actions;

use App\Domain\Media\Models\TradeScreenshot;
use Illuminate\Support\Facades\Storage;

final class DeleteTradeScreenshotAction
{
    public function __invoke(TradeScreenshot $screenshot): void
    {
        Storage::disk($screenshot->disk)->delete($screenshot->path);
        $screenshot->delete();
    }
}
