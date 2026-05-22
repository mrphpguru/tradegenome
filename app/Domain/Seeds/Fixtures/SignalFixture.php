<?php

namespace App\Domain\Seeds\Fixtures;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Seeds\Support\DeterministicUuid;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use Carbon\CarbonImmutable;

final class SignalFixture
{
    public function __construct(private readonly ProvenanceRecorder $recorder)
    {
    }

    public function create(
        StrategyExecution $execution,
        BehavioralSignalType $type,
        BehavioralSignalTier $tier,
        BehavioralSignalCategory $category,
        BehavioralSignalSource $source,
        BehavioralSignalStatus $status,
        BehavioralSignalDetectionMode $detectionMode,
        float $confidence,
        CarbonImmutable $detectedAt,
        array $evidence,
        string $scenario,
        string $persona,
        int $ordinal,
        ?BehavioralSignalSeverity $severity = null,
        ?string $ruleKey = null,
        ?string $ruleVersion = null,
        array $payload = [],
    ): BehavioralSignal {
        $signal = BehavioralSignal::query()->create([
            'user_id'               => $execution->user_id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $execution->strategy_version_id,
            'type'                  => $type->value,
            'tier'                  => $tier->value,
            'category'              => $category->value,
            'source'                => $source->value,
            'detection_mode'        => $detectionMode->value,
            'status'                => $status->value,
            'confidence'            => $confidence,
            'severity'              => $severity?->value,
            'evidence'              => $evidence,
            'artifact_hash'         => DeterministicUuid::hash($scenario, 'signal', $ordinal),
            'rule_key'              => $ruleKey,
            'rule_version'          => $ruleVersion,
            'detected_at'           => $detectedAt,
            'confirmed_at'          => $status === BehavioralSignalStatus::Confirmed ? $detectedAt : null,
            'created_at'            => $detectedAt,
            'updated_at'            => $detectedAt,
        ]);

        $this->recorder->record($signal, $scenario, $persona, $payload, $detectedAt);

        return $signal;
    }
}
