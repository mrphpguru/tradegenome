<?php

namespace App\Domain\Behavior\Services\Rules;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Services\SignalDetectionContext;
use App\Domain\Execution\Enums\LegKind;

final class PartialProfitTakenRule implements MechanicalSignalRule
{
    public const KEY = 'mechanical.partial_profit_taken.v1';

    public function detect(SignalDetectionContext $context): array
    {
        $partialExitLegIds = [];
        $partialExitQuantity = '0';

        foreach ($context->legs as $leg) {
            if ($this->kind($leg) !== LegKind::PartialExit) {
                continue;
            }

            $partialExitLegIds[] = $leg->id ?? null;
            $partialExitQuantity = bcadd($partialExitQuantity, (string) $leg->quantity, 8);
        }

        if ($partialExitLegIds === []) {
            return [];
        }

        return [
            SignalFactory::mechanical(
                type: BehavioralSignalType::PartialProfitTaken,
                category: BehavioralSignalCategory::PositionManagement,
                source: BehavioralSignalSource::TradeLegs,
                severity: BehavioralSignalSeverity::Info,
                evidence: [
                    'reason' => 'One or more partial exit legs were recorded.',
                    'partial_exit_leg_ids' => $partialExitLegIds,
                    'partial_exit_quantity' => bcadd($partialExitQuantity, '0', 8),
                ],
                ruleKey: self::KEY,
            ),
        ];
    }

    private function kind(object $leg): LegKind
    {
        return $leg->kind instanceof LegKind ? $leg->kind : LegKind::from($leg->kind);
    }
}
