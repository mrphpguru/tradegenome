<?php

namespace App\Domain\Media\Services;

use App\Domain\Media\Actions\DeleteTradeScreenshotAction;
use App\Domain\Media\Actions\UploadTradeScreenshotAction;
use App\Domain\Media\DTOs\ScreenshotUploadData;
use App\Domain\Media\Models\TradeScreenshot;
use Illuminate\Support\Facades\DB;

final class TradeScreenshotService
{
    public function __construct(
        private readonly UploadTradeScreenshotAction $upload,
        private readonly DeleteTradeScreenshotAction $delete,
    ) {
    }

    public function upload(ScreenshotUploadData $data): TradeScreenshot
    {
        return DB::transaction(fn (): TradeScreenshot => ($this->upload)($data));
    }

    public function delete(TradeScreenshot $screenshot): void
    {
        DB::transaction(fn () => ($this->delete)($screenshot));
    }
}
