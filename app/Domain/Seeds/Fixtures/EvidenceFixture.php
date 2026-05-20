<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Evidence\Enums\EvidenceCategory;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use Carbon\CarbonImmutable;

final class EvidenceFixture
{
    public function __construct(
        private readonly ProvenanceRecorder $recorder,
        private readonly EvidenceAssetPack $assetPack,
    ) {
    }

    public function create(
        StrategyExecution $execution,
        string $assetSlug,
        EvidenceCategory $category,
        CarbonImmutable $capturedAt,
        string $scenario,
        string $persona,
        ?TradeLeg $leg = null,
        ?string $caption = null,
        array $payload = [],
    ): ExecutionEvidence {
        $this->assetPack->ensureOnDisk();

        $evidence = ExecutionEvidence::query()->create([
            'user_id'              => $execution->user_id,
            'strategy_execution_id'=> $execution->id,
            'trade_leg_id'         => $leg?->id,
            'category'             => $category->value,
            'disk'                 => $this->assetPack->diskName(),
            'path'                 => $this->assetPack->pathFor($assetSlug),
            'original_name'        => $this->assetPack->originalName($assetSlug),
            'mime_type'            => $this->assetPack->mimeType(),
            'size_bytes'           => $this->assetPack->sizeBytes(),
            'caption'              => $caption,
            'captured_at'          => $capturedAt,
        ]);

        $this->recorder->record($evidence, $scenario, $persona, $payload, $capturedAt);

        return $evidence;
    }
}
