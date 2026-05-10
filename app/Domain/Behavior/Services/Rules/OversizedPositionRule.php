<?php

namespace App\Domain\Behavior\Services\Rules;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Services\SignalDetectionContext;

final class OversizedPositionRule implements MechanicalSignalRule
{
    public const KEY = 'mechanical.oversized_position.v1';

    public function detect(SignalDetectionContext $context): array
    {
        if ($context->execution->planned_quantity === null) {
            return [];
        }

        $plannedQuantity = (string) $context->execution->planned_quantity;
        $actualQuantity = $context->metrics->totalQuantity;

        if (bccomp($plannedQuantity, '0', 8) <= 0 || bccomp($actualQuantity, $plannedQuantity, 8) <= 0) {
            return [];
        }

        $ratio = bcdiv($actualQuantity, $plannedQuantity, 4);
        $severity = bccomp($ratio, '1.5000', 4) >= 0
            ? BehavioralSignalSeverity::High
            : BehavioralSignalSeverity::Medium;

        return [
            SignalFactory::mechanical(
                type: BehavioralSignalType::OversizedPosition,
                category: BehavioralSignalCategory::RiskManagement,
                source: BehavioralSignalSource::ExecutionMetrics,
                severity: $severity,
                evidence: [
                    'reason' => 'Actual opening quantity exceeded planned quantity.',
                    'planned_quantity' => bcadd($plannedQuantity, '0', 8),
                    'actual_quantity' => $actualQuantity,
                    'oversize_ratio' => $ratio,
                ],
                ruleKey: self::KEY,
            ),
        ];
    }
}
