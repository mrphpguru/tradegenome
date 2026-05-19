<?php

namespace App\Domain\Evidence\DTOs;

use App\Domain\Evidence\Enums\EvidenceCategory;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;

final readonly class EvidenceUploadData
{
    public function __construct(
        public int $userId,
        public int $executionId,
        public ?int $tradeLegId,
        public EvidenceCategory $category,
        public UploadedFile $file,
        public ?string $caption,
        public CarbonImmutable $capturedAt,
    ) {
    }
}
