<?php

namespace App\Domain\Validation\Library\Learning;

use App\Domain\Validation\Library\Enums\LearningSection;
use App\Domain\Validation\Library\Learning\Actions\DeleteLearningAssetAction;
use App\Domain\Validation\Library\Learning\Actions\UploadLearningAssetAction;
use App\Domain\Validation\Library\Learning\DTOs\LearningAssetData;
use App\Domain\Validation\Library\Models\StrategyLearningAsset;
use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The write + read facade for learning assets (Strategy Library V2). Mirrors EvidenceService:
 * transactional create/delete via Actions, plus the read grouping the detail page consumes. All
 * mutation is admin-gated at the surface (LearningAssetPolicy / super-admin route).
 */
final class LearningAssetService
{
    public function __construct(
        private readonly UploadLearningAssetAction $upload,
        private readonly DeleteLearningAssetAction $delete,
    ) {}

    public function create(LearningAssetData $data): StrategyLearningAsset
    {
        return DB::transaction(fn (): StrategyLearningAsset => ($this->upload)($data));
    }

    public function delete(StrategyLearningAsset $asset): void
    {
        DB::transaction(fn () => ($this->delete)($asset));
    }

    public function togglePublished(StrategyLearningAsset $asset): void
    {
        $asset->update(['published' => ! $asset->published]);
    }

    /** Nudge an asset up or down within its section by swapping display_order with its neighbour. */
    public function move(StrategyLearningAsset $asset, string $direction): void
    {
        $neighbour = StrategyLearningAsset::query()
            ->where('strategy_definition_id', $asset->strategy_definition_id)
            ->where('section', $asset->section->value)
            ->when($direction === 'up',
                fn ($q) => $q->where('display_order', '<', $asset->display_order)->orderByDesc('display_order'),
                fn ($q) => $q->where('display_order', '>', $asset->display_order)->orderBy('display_order'),
            )
            ->first();

        if ($neighbour === null) {
            return;
        }

        DB::transaction(function () use ($asset, $neighbour) {
            [$a, $b] = [$asset->display_order, $neighbour->display_order];
            $asset->update(['display_order' => $b]);
            $neighbour->update(['display_order' => $a]);
        });
    }

    /**
     * Published assets for a strategy, grouped by section in teaching order (detail page).
     *
     * @return Collection<string, Collection<int, StrategyLearningAsset>>
     */
    public function publishedBySection(StrategyDefinition $strategy): Collection
    {
        return $this->grouped($strategy, publishedOnly: true);
    }

    /**
     * Every asset for a strategy, grouped by section (admin manager — includes unpublished).
     *
     * @return Collection<string, Collection<int, StrategyLearningAsset>>
     */
    public function allBySection(StrategyDefinition $strategy): Collection
    {
        return $this->grouped($strategy, publishedOnly: false);
    }

    /** @return Collection<string, Collection<int, StrategyLearningAsset>> */
    private function grouped(StrategyDefinition $strategy, bool $publishedOnly): Collection
    {
        return StrategyLearningAsset::query()
            ->where('strategy_definition_id', $strategy->id)
            ->when($publishedOnly, fn ($q) => $q->where('published', true))
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (StrategyLearningAsset $a) => $a->section->value)
            ->sortBy(fn ($_, string $section) => LearningSection::from($section)->weight());
    }
}
