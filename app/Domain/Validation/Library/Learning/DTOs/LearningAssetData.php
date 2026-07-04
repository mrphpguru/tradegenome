<?php

namespace App\Domain\Validation\Library\Learning\DTOs;

use App\Domain\Validation\Library\Enums\LearningSection;
use Illuminate\Http\UploadedFile;

/**
 * The input for creating a learning asset — either an uploaded file OR an embed URL (exactly one).
 * The render type is inferred from the file's MIME (uploads) or fixed to YouTube (embeds), so the
 * admin never has to hand-classify it.
 */
final readonly class LearningAssetData
{
    public function __construct(
        public int $strategyId,
        public LearningSection $section,
        public ?UploadedFile $file = null,
        public ?string $url = null,
        public ?string $title = null,
        public ?string $caption = null,
        public ?string $alt = null,
        public int $displayOrder = 0,
        public bool $published = true,
        public ?int $uploadedBy = null,
    ) {}
}
