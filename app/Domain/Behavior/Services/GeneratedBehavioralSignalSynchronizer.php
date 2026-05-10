<?php

namespace App\Domain\Behavior\Services;

use App\Domain\Behavior\DTOs\DetectedBehavioralSignal;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class GeneratedBehavioralSignalSynchronizer
{
    /**
     * @param list<DetectedBehavioralSignal> $signals
     */
    public function syncForExecution(StrategyExecution $execution, array $signals): void
    {
        $now = CarbonImmutable::now();
        $currentHashes = [];

        foreach ($signals as $signal) {
            $hash = $this->hash($execution, $signal);
            $currentHashes[] = $hash;

            $existing = BehavioralSignal::query()
                ->where('strategy_execution_id', $execution->id)
                ->where('artifact_hash', $hash)
                ->first();

            if ($existing !== null) {
                $this->restoreOrFinalizeExisting($existing, $execution);
                continue;
            }

            BehavioralSignal::query()->create([
                'user_id' => $execution->user_id,
                'strategy_execution_id' => $execution->id,
                'execution_group_id' => $execution->execution_group_id,
                'strategy_version_id' => $execution->strategy_version_id,
                'type' => $signal->type->value,
                'tier' => $signal->tier->value,
                'category' => $signal->category->value,
                'source' => $signal->source->value,
                'detection_mode' => $signal->detectionMode->value,
                'status' => $this->initialStatus($execution)->value,
                'confidence' => $signal->confidence,
                'severity' => $signal->severity?->value,
                'evidence' => $signal->evidence,
                'artifact_hash' => $hash,
                'rule_key' => $signal->ruleKey,
                'rule_version' => $signal->ruleVersion,
                'detected_at' => $now,
            ]);
        }

        $this->markStaleGeneratedSignals($execution, $currentHashes, $now);
    }

    private function restoreOrFinalizeExisting(BehavioralSignal $signal, StrategyExecution $execution): void
    {
        if (! in_array($signal->status, [BehavioralSignalStatus::Superseded, BehavioralSignalStatus::Provisional], true)) {
            return;
        }

        $signal->forceFill([
            'status' => $this->initialStatus($execution)->value,
            'superseded_at' => null,
        ])->save();
    }

    /**
     * @param list<string> $currentHashes
     */
    private function markStaleGeneratedSignals(StrategyExecution $execution, array $currentHashes, CarbonImmutable $now): void
    {
        $query = BehavioralSignal::query()
            ->where('strategy_execution_id', $execution->id)
            ->where('detection_mode', BehavioralSignalDetectionMode::Automatic->value)
            ->whereIn('status', [
                BehavioralSignalStatus::Detected->value,
                BehavioralSignalStatus::Provisional->value,
            ]);

        if ($currentHashes !== []) {
            $query->whereNotIn('artifact_hash', $currentHashes);
        }

        /** @var Collection<int, BehavioralSignal> $staleSignals */
        $staleSignals = $query->get();

        foreach ($staleSignals as $staleSignal) {
            $staleSignal->forceFill([
                'status' => BehavioralSignalStatus::Superseded->value,
                'superseded_at' => $now,
            ])->save();
        }
    }

    private function initialStatus(StrategyExecution $execution): BehavioralSignalStatus
    {
        return $execution->status === ExecutionStatus::Closed
            ? BehavioralSignalStatus::Detected
            : BehavioralSignalStatus::Provisional;
    }

    private function hash(StrategyExecution $execution, DetectedBehavioralSignal $signal): string
    {
        $payload = [
            'execution_id' => $execution->id,
            'type' => $signal->type->value,
            'rule_key' => $signal->ruleKey,
            'rule_version' => $signal->ruleVersion,
            'evidence' => $signal->evidence,
        ];

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
