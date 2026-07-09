<?php

namespace App\Domain\Validation\Library\Learning\Actions;

use App\Domain\Validation\Library\Enums\MediaType;
use App\Domain\Validation\Library\Learning\DTOs\LearningAssetData;
use App\Domain\Validation\Library\Models\StrategyLearningAsset;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Creates a learning asset from either an uploaded file or an embed URL (Strategy Library V2).
 * Mirrors UploadEvidenceAction: ULID filenames, disk stored on the row for S3-portability. The disk
 * is the public disk so admin-authored educational media is directly viewable (not private, unlike
 * trade Evidence). Storage path is namespaced per strategy.
 */
final class UploadLearningAssetAction
{
    public function __invoke(LearningAssetData $data): StrategyLearningAsset
    {
        $disk = config('library.learning_disk', 'public');

        if ($data->file !== null) {
            $mime = $data->file->getMimeType() ?? 'application/octet-stream';
            $type = MediaType::fromMime($mime);

            $directory = sprintf('library/%d', $data->strategyId);
            $extension = $data->file->getClientOriginalExtension() ?: $data->file->extension();
            $filename = (string) Str::ulid().($extension ? '.'.$extension : '');
            $path = $data->file->storeAs($directory, $filename, $disk);

            return StrategyLearningAsset::create([
                'strategy_definition_id' => $data->strategyId,
                'type' => $type,
                'section' => $data->section,
                'disk' => $disk,
                'path' => $path,
                'original_name' => $data->file->getClientOriginalName(),
                'mime_type' => $mime,
                'size_bytes' => $data->file->getSize() ?: 0,
                'title' => $data->title,
                'caption' => $data->caption,
                'alt' => $data->alt,
                'display_order' => $data->displayOrder,
                'published' => $data->published,
                'uploaded_by' => $data->uploadedBy,
            ]);
        }

        if ($data->url === null || trim($data->url) === '') {
            throw new InvalidArgumentException('A learning asset needs either an uploaded file or a URL.');
        }

        return StrategyLearningAsset::create([
            'strategy_definition_id' => $data->strategyId,
            'type' => MediaType::Youtube,
            'section' => $data->section,
            'url' => trim($data->url),
            'title' => $data->title,
            'caption' => $data->caption,
            'alt' => $data->alt,
            'display_order' => $data->displayOrder,
            'published' => $data->published,
            'uploaded_by' => $data->uploadedBy,
        ]);
    }
}
