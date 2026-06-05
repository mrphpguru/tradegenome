<?php

namespace App\Domain\BrokerImport\Services;

use App\Domain\BrokerImport\DTOs\CarryForwardPosition;
use App\Domain\BrokerImport\DTOs\ContractNoteFill;
use App\Domain\BrokerImport\DTOs\ContractSummaryLine;
use App\Domain\BrokerImport\DTOs\FillAggregationResult;
use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\BrokerImport\Symbols\KotakContractSymbolParser;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegSide;
use Carbon\CarbonImmutable;

/**
 * Aggregates raw contract-note fills into closed, per-instrument trade
 * positions (NormalizedRow), the same shape the IMP-1 compose screen +
 * ImportTradeDraftsAction already consume.
 *
 * Per instrument, fills are ordered by time and walked, netting buys
 * against sells. A position closes when the running net returns to zero
 * and is emitted as one NormalizedRow (scaling-in collapses into a
 * single weighted-average leg per side). A fill that crosses zero is
 * split: the part that closes the current position, the remainder opens
 * an opposite one — this is how same-instrument long-then-short intraday
 * activity becomes two executions instead of netting away
 * (docs/IMP-2 §6). Fills left open at the end of the note are reported
 * as carry-forward, not imported.
 *
 * P&L is derived from fill prices (D4 — no broker net-P&L line, no
 * charges modeled). bcmath truncates per the project invariant; the
 * weighted averages used for the legs are reused for P&L so the stored
 * figure stays consistent with the legs. When the broker's per-contract
 * summary is supplied, the aggregation is cross-checked against it and
 * any discrepancy is reported (not blocking).
 */
final class FillAggregator
{
    private const SCALE = 8; // matches trade_legs.price decimal(20,8)

    public function __construct(
        private readonly KotakContractSymbolParser $symbolParser,
    ) {
    }

    /**
     * @param  list<ContractNoteFill>     $fills
     * @param  list<ContractSummaryLine>  $summary  broker's per-contract aggregates, for cross-check
     */
    public function aggregate(array $fills, array $summary = []): FillAggregationResult
    {
        $byInstrument = [];
        foreach ($fills as $fill) {
            $byInstrument[$fill->instrument][] = $fill;
        }

        $rows = [];
        $carryForward = [];

        foreach ($byInstrument as $instrument => $group) {
            $sorted = $this->sortByTime($group);
            $this->walkInstrument((string) $instrument, $group[0]->exchange, $sorted, $rows, $carryForward);
        }

        return new FillAggregationResult($rows, $carryForward, $this->crossCheck($rows, $summary));
    }

    /**
     * @param  list<ContractNoteFill>      $fills  ordered by time
     * @param  list<NormalizedRow>         $rows
     * @param  list<CarryForwardPosition>  $carryForward
     */
    private function walkInstrument(string $instrument, string $exchange, array $fills, array &$rows, array &$carryForward): void
    {
        $position = null;

        foreach ($fills as $fill) {
            $remaining = $fill->quantity;

            while ($remaining > 0) {
                $position ??= $this->newPosition();

                $net = $position['buyQty'] - $position['sellQty'];
                $opening = $net === 0;
                $adding = ($net > 0 && $fill->side === LegSide::Buy) || ($net < 0 && $fill->side === LegSide::Sell);

                if ($opening || $adding) {
                    if ($opening) {
                        $position['openSide'] = $fill->side;
                    }
                    $this->allocate($position, $fill, $remaining);
                    $remaining = 0;

                    continue;
                }

                // Opposite side: reduce the open position, up to its size.
                $reduce = min($remaining, abs($net));
                $this->allocate($position, $fill, $reduce);
                $remaining -= $reduce;

                if ($position['buyQty'] === $position['sellQty']) {
                    $rows[] = $this->finalize($instrument, $exchange, $position);
                    $position = null; // remainder (if any) opens an opposite position
                }
            }
        }

        if ($position !== null) {
            $carryForward[] = $this->carryForwardFrom($instrument, $position);
        }
    }

    /**
     * @return array{buyQty: int, buyCost: string, sellQty: int, sellCost: string, firstTime: ?CarbonImmutable, lastTime: ?CarbonImmutable, openSide: ?LegSide}
     */
    private function newPosition(): array
    {
        return [
            'buyQty' => 0, 'buyCost' => '0',
            'sellQty' => 0, 'sellCost' => '0',
            'firstTime' => null, 'lastTime' => null,
            'openSide' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $position
     */
    private function allocate(array &$position, ContractNoteFill $fill, int $qty): void
    {
        $cost = bcmul($fill->price, (string) $qty, self::SCALE);

        if ($fill->side === LegSide::Buy) {
            $position['buyQty'] += $qty;
            $position['buyCost'] = bcadd($position['buyCost'], $cost, self::SCALE);
        } else {
            $position['sellQty'] += $qty;
            $position['sellCost'] = bcadd($position['sellCost'], $cost, self::SCALE);
        }

        if ($fill->tradeTime !== null) {
            if ($position['firstTime'] === null || $fill->tradeTime->lt($position['firstTime'])) {
                $position['firstTime'] = $fill->tradeTime;
            }
            if ($position['lastTime'] === null || $fill->tradeTime->gt($position['lastTime'])) {
                $position['lastTime'] = $fill->tradeTime;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $position
     */
    private function finalize(string $instrument, string $exchange, array $position): NormalizedRow
    {
        $buyQty = $position['buyQty'];
        $sellQty = $position['sellQty'];
        $buyAvg = $buyQty > 0 ? bcdiv($position['buyCost'], (string) $buyQty, self::SCALE) : '0';
        $sellAvg = $sellQty > 0 ? bcdiv($position['sellCost'], (string) $sellQty, self::SCALE) : '0';

        $realizedPnl = bcsub(
            bcmul($sellAvg, (string) $sellQty, self::SCALE),
            bcmul($buyAvg, (string) $buyQty, self::SCALE),
            self::SCALE,
        );

        $openedAt = $position['firstTime'];
        $parsed = $this->symbolParser->parse($instrument, $openedAt);

        return new NormalizedRow(
            symbolRaw: $instrument,
            underlying: $parsed?->underlying,
            strike: $parsed?->strike,
            optType: $parsed?->optType,
            expiry: $parsed?->expiry,
            exchange: $exchange,
            product: '',
            buyQty: $buyQty,
            buyAvgPrice: $buyAvg,
            sellQty: $sellQty,
            sellAvgPrice: $sellAvg,
            realizedPnl: $realizedPnl,
            status: 'CLOSE',
            unparseable: $parsed === null,
            unparseableReason: $parsed === null ? 'Contract description does not match expected option format' : null,
            openedAt: $openedAt,
            closedAt: $position['lastTime'],
            direction: $position['openSide'] === LegSide::Sell ? Direction::Short : Direction::Long,
        );
    }

    /**
     * @param  array<string, mixed>  $position
     */
    private function carryForwardFrom(string $instrument, array $position): CarryForwardPosition
    {
        $net = $position['buyQty'] - $position['sellQty'];

        return new CarryForwardPosition(
            instrument: $instrument,
            netQuantity: abs($net),
            side: $net > 0 ? LegSide::Buy : LegSide::Sell,
        );
    }

    /**
     * Compare aggregated closed positions against the broker's printed
     * per-contract summary. Only contracts with BOTH a buy and a sell
     * summary line are checked — a one-sided summary line means the other
     * leg was brought forward, so it can't close from this note's fills.
     *
     * @param  list<NormalizedRow>         $rows
     * @param  list<ContractSummaryLine>   $summary
     * @return list<string>
     */
    private function crossCheck(array $rows, array $summary): array
    {
        if ($summary === []) {
            return [];
        }

        // Broker's expected buy/sell qty per contract, where both sides traded.
        $expected = [];
        foreach ($summary as $line) {
            if ($line->broughtForward || $line->side === null) {
                continue;
            }
            $expected[$line->instrument][$line->side->value] = $line->quantity;
        }

        // Our aggregated buy/sell qty per contract.
        $actual = [];
        foreach ($rows as $row) {
            $actual[$row->symbolRaw]['buy'] = ($actual[$row->symbolRaw]['buy'] ?? 0) + $row->buyQty;
            $actual[$row->symbolRaw]['sell'] = ($actual[$row->symbolRaw]['sell'] ?? 0) + $row->sellQty;
        }

        $warnings = [];
        foreach ($expected as $instrument => $sides) {
            if (! isset($sides['buy'], $sides['sell'])) {
                continue; // one-sided → brought-forward, not closeable here
            }

            $haveBuy = $actual[$instrument]['buy'] ?? 0;
            $haveSell = $actual[$instrument]['sell'] ?? 0;

            if ($haveBuy !== $sides['buy'] || $haveSell !== $sides['sell']) {
                $warnings[] = sprintf(
                    '%s: aggregated %d buy / %d sell, broker summary shows %d / %d.',
                    $instrument, $haveBuy, $haveSell, $sides['buy'], $sides['sell'],
                );
            }
        }

        return $warnings;
    }

    /**
     * @param  list<ContractNoteFill>  $fills
     * @return list<ContractNoteFill>
     */
    private function sortByTime(array $fills): array
    {
        // PHP 8 usort is stable, so equal/absent times keep note order.
        usort($fills, function (ContractNoteFill $a, ContractNoteFill $b) {
            if ($a->tradeTime === null && $b->tradeTime === null) {
                return 0;
            }
            if ($a->tradeTime === null) {
                return 1;
            }
            if ($b->tradeTime === null) {
                return -1;
            }

            return $a->tradeTime->getTimestamp() <=> $b->tradeTime->getTimestamp();
        });

        return $fills;
    }
}
