<?php

namespace App\Domain\Behavior\Services\Rules;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Services\SignalDetectionContext;

final class ScaledWinnerRule extends ScaleInBehavior
{
    public const KEY = 'mechanical.scaled_winner.v1';

    public function detect(SignalDetectionContext $context): array
    {
        $signals = [];

        foreach ($this->scaleInComparisons($context) as $comparison) {
            if ($comparison['comparison'] <= 0) {
                continue;
            }

            $leg = $comparison['leg'];
            $signals[] = SignalFactory::mechanical(
                type: BehavioralSignalType::ScaledWinner,
                category: BehavioralSignalCategory::PositionManagement,
                source: BehavioralSignalSource::TradeLegs,
                severity: BehavioralSignalSeverity::Info,
                evidence: [
                    'reason' => 'Scale-in was added at a favorable price versus the previous average entry.',
                    'scale_in_leg_id' => $leg->id ?? null,
                    'direction' => $context->execution->direction->value,
                    'previous_average_entry' => $comparison['previous_average_entry'],
                    'scale_in_price' => (string) $leg->price,
                    'scale_in_quantity' => (string) $leg->quantity,
                ],
                ruleKey: self::KEY,
            );
        }

        return $signals;
    }
}
