<?php

namespace App\Domain\Validation\Library\Learning\Actions;

use App\Domain\Validation\Library\Models\StrategyLearningAsset;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes a learning asset and its backing file (if any). The embed case has no file to remove.
 */
final class DeleteLearningAssetAction
{
    public function __invoke(StrategyLearningAsset $asset): void
    {
        if ($asset->path !== null && $asset->disk !== null) {
            Storage::disk($asset->disk)->delete($asset->path);
        }

        $asset->delete();
    }
}
