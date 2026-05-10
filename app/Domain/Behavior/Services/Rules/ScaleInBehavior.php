<?php

namespace App\Domain\Behavior\Services\Rules;

use App\Domain\Behavior\Services\SignalDetectionContext;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;

abstract class ScaleInBehavior implements MechanicalSignalRule
{
    protected const SCALE = 8;

    /**
     * @return list<array{leg: object, previous_average_entry: string, comparison: int}>
     */
    protected function scaleInComparisons(SignalDetectionContext $context): array
    {
        $openQuantity = '0';
        $openCost = '0';
        $comparisons = [];

        foreach ($context->legs as $leg) {
            $kind = $this->kind($leg);

            if (! $kind->isOpening()) {
                continue;
            }

            if ($kind === LegKind::ScaleIn && bccomp($openQuantity, '0', self::SCALE) > 0) {
                $previousAverage = bcdiv($openCost, $openQuantity, self::SCALE);
                $comparison = $this->scaleInComparison(
                    direction: $context->execution->direction,
                    scaleInPrice: (string) $leg->price,
                    previousAverage: $previousAverage,
                );

                if ($comparison !== 0) {
                    $comparisons[] = [
                        'leg' => $leg,
                        'previous_average_entry' => $previousAverage,
                        'comparison' => $comparison,
                    ];
                }
            }

            $openQuantity = bcadd($openQuantity, (string) $leg->quantity, self::SCALE);
            $openCost = bcadd(
                $openCost,
                bcmul((string) $leg->price, (string) $leg->quantity, self::SCALE),
                self::SCALE,
            );
        }

        return $comparisons;
    }

    private function scaleInComparison(Direction $direction, string $scaleInPrice, string $previousAverage): int
    {
        $priceComparison = bccomp($scaleInPrice, $previousAverage, self::SCALE);

        return $direction === Direction::Long ? $priceComparison : -$priceComparison;
    }

    private function kind(object $leg): LegKind
    {
        return $leg->kind instanceof LegKind ? $leg->kind : LegKind::from($leg->kind);
    }
}
