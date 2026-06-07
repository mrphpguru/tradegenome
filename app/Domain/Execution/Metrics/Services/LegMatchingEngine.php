<?php

namespace App\Domain\Execution\Metrics\Services;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Metrics\DTOs\LegRealization;
use App\Domain\Execution\Metrics\DTOs\OpenLot;
use DomainException;

final class LegMatchingEngine
{
    public const SCALE = 8;

    /**
     * @return array{realizations: list<LegRealization>, open_quantity: string, closed_quantity: string, total_quantity: string}
     */
    public function match(iterable $legs, Direction $direction): array
    {
        $openLots = [];
        $realizations = [];
        $totalQuantity = '0';
        $closedQuantity = '0';

        foreach ($legs as $leg) {
            $kind = $this->kind($leg);
            $side = $this->side($leg);
            $quantity = (string) $leg->quantity;
            $price = (string) $leg->price;

            $quantitySign = bccomp($quantity, '0', self::SCALE);
            if ($quantitySign < 0) {
                throw new DomainException('Trade leg quantity must be greater than zero.');
            }
            // A zero-size fill carries no position — skip it rather than fail
            // the whole match (and the review/replay surfaces that read it).
            if ($quantitySign === 0) {
                continue;
            }

            if ($kind->isOpening()) {
                $this->assertOpeningSide($direction, $side);
                $openLots[] = new OpenLot($quantity, $price);
                $totalQuantity = bcadd($totalQuantity, $quantity, self::SCALE);
                continue;
            }

            if (! $kind->isClosing()) {
                throw new DomainException("Unsupported trade leg kind [{$kind->value}].");
            }

            $this->assertClosingSide($direction, $side);

            $remainingToClose = $quantity;
            $legGrossPnl = '0';

            while (bccomp($remainingToClose, '0', self::SCALE) > 0) {
                if ($openLots === []) {
                    throw new DomainException('Closing quantity cannot exceed open quantity.');
                }

                $lot = array_shift($openLots);
                $matchedQuantity = $this->min($remainingToClose, $lot->quantity);
                $grossPnl = $this->grossPnl($direction, $matchedQuantity, $lot->price, $price);

                $legGrossPnl = bcadd($legGrossPnl, $grossPnl, self::SCALE);
                $closedQuantity = bcadd($closedQuantity, $matchedQuantity, self::SCALE);
                $remainingToClose = bcsub($remainingToClose, $matchedQuantity, self::SCALE);

                $lotRemaining = bcsub($lot->quantity, $matchedQuantity, self::SCALE);
                if (bccomp($lotRemaining, '0', self::SCALE) > 0) {
                    array_unshift($openLots, $lot->withQuantity($lotRemaining));
                }
            }

            $realizations[] = new LegRealization($quantity, $legGrossPnl, $leg->id ?? null);
        }

        return [
            'realizations' => $realizations,
            'open_quantity' => $this->decimal($this->sumOpenLots($openLots)),
            'closed_quantity' => $this->decimal($closedQuantity),
            'total_quantity' => $this->decimal($totalQuantity),
        ];
    }

    private function grossPnl(Direction $direction, string $quantity, string $entryPrice, string $exitPrice): string
    {
        $perUnit = $direction === Direction::Long
            ? bcsub($exitPrice, $entryPrice, self::SCALE)
            : bcsub($entryPrice, $exitPrice, self::SCALE);

        return bcmul($perUnit, $quantity, self::SCALE);
    }

    /**
     * @param list<OpenLot> $openLots
     */
    private function sumOpenLots(array $openLots): string
    {
        $total = '0';

        foreach ($openLots as $lot) {
            $total = bcadd($total, $lot->quantity, self::SCALE);
        }

        return $total;
    }

    private function min(string $left, string $right): string
    {
        return bccomp($left, $right, self::SCALE) <= 0 ? $left : $right;
    }

    private function decimal(string $value): string
    {
        return bcadd($value, '0', self::SCALE);
    }

    private function assertOpeningSide(Direction $direction, LegSide $side): void
    {
        $expected = $direction === Direction::Long ? LegSide::Buy : LegSide::Sell;

        if ($side !== $expected) {
            throw new DomainException('Opening legs must match the execution direction.');
        }
    }

    private function assertClosingSide(Direction $direction, LegSide $side): void
    {
        $expected = $direction === Direction::Long ? LegSide::Sell : LegSide::Buy;

        if ($side !== $expected) {
            throw new DomainException('Closing legs must reduce the execution direction.');
        }
    }

    private function kind(object $leg): LegKind
    {
        return $leg->kind instanceof LegKind ? $leg->kind : LegKind::from($leg->kind);
    }

    private function side(object $leg): LegSide
    {
        return $leg->side instanceof LegSide ? $leg->side : LegSide::from($leg->side);
    }
}
