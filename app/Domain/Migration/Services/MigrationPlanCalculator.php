<?php

namespace App\Domain\Migration\Services;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Migration\DTOs\LegacyMigrationPlan;
use App\Domain\Migration\DTOs\LegacyTradeDiff;
use App\Domain\Migration\DTOs\MigrationAnomaly;
use App\Domain\Migration\Enums\AnomalyKind;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use App\Domain\Trades\Models\Trade;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Phase 5 step 5a dry-run engine.
 *
 * For each of a user's legacy trades, produces a LegacyTradeDiff
 * describing the proposed StrategyExecution + leg shape AND any
 * data-quality anomalies that would block migration.
 *
 * Pure read-only — no writes anywhere. Safe to run repeatedly.
 *
 * Per docs/LEGACY_CUTOVER.md §6 / decision #6: presence of any anomaly
 * halts migration. The operator resolves anomalies manually before
 * migrating.
 */
final class MigrationPlanCalculator
{
    public function planFor(User $user): LegacyMigrationPlan
    {
        $trades = Trade::query()
            ->where('user_id', $user->id)
            ->orderBy('opened_at')
            ->orderBy('id')
            ->get();

        $diffs = $trades->map(fn (Trade $t) => $this->diffFor($t))->all();

        return new LegacyMigrationPlan(
            user:        $user,
            generatedAt: CarbonImmutable::now(),
            diffs:       array_values($diffs),
        );
    }

    private function diffFor(Trade $trade): LegacyTradeDiff
    {
        $anomalies = $this->detectAnomalies($trade);

        $inferredDirection = $this->inferDirection($trade);
        $mappedStatus      = $this->mapStatus($trade);

        $plannedAt = $trade->opened_at !== null ? CarbonImmutable::instance($trade->opened_at) : null;
        $openedAt  = $plannedAt;
        $closedAt  = $trade->closed_at !== null ? CarbonImmutable::instance($trade->closed_at) : null;

        $willCreateEntryLeg = $trade->entry_price !== null && $this->isPositiveQuantity($trade);
        $willCreateExitLeg  = $mappedStatus === ExecutionStatus::Closed
            && $trade->exit_price !== null
            && $closedAt !== null
            && $willCreateEntryLeg;

        return new LegacyTradeDiff(
            legacy:              $trade,
            inferredDirection:   $inferredDirection,
            mappedStatus:        $mappedStatus,
            plannedAt:           $plannedAt,
            openedAt:            $openedAt,
            closedAt:            $closedAt,
            proposedRealizedPnl: $trade->pnl !== null ? (string) $trade->pnl : null,
            willCreateEntryLeg:  $willCreateEntryLeg,
            willCreateExitLeg:   $willCreateExitLeg,
            anomalies:           $anomalies,
        );
    }

    /**
     * @return list<MigrationAnomaly>
     */
    private function detectAnomalies(Trade $trade): array
    {
        $anomalies = [];

        if ($trade->status === TradeStatus::Open && $trade->exit_price !== null) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::StatusOpenButExitSet,
                "Trade #{$trade->id} status=open but exit_price={$trade->exit_price}",
            );
        }

        if ($trade->status === TradeStatus::Closed && $trade->exit_price === null) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::StatusClosedButExitMissing,
                "Trade #{$trade->id} status=closed but exit_price is null",
            );
        }

        if ($trade->status === TradeStatus::Closed && $trade->closed_at === null) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::StatusClosedButClosedAtMissing,
                "Trade #{$trade->id} status=closed but closed_at is null",
            );
        }

        if (! $this->isPositiveQuantity($trade)) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::QuantityZeroOrNull,
                "Trade #{$trade->id} quantity is zero or null (raw={$trade->quantity})",
            );
        }

        if ($trade->entry_price === null) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::EntryPriceMissing,
                "Trade #{$trade->id} entry_price is null",
            );
        }

        if ($trade->opened_at === null) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::OpenedAtMissing,
                "Trade #{$trade->id} opened_at is null",
            );
        }

        if ($trade->status === TradeStatus::Closed && $trade->pnl === null) {
            $anomalies[] = new MigrationAnomaly(
                AnomalyKind::PnlMissingOnClosedTrade,
                "Trade #{$trade->id} status=closed but pnl is null",
            );
        }

        // Direction-vs-pnl agreement check — only meaningful when we have
        // all the inputs to make the comparison.
        if ($trade->status === TradeStatus::Closed
            && $trade->entry_price !== null
            && $trade->exit_price !== null
            && $trade->pnl !== null
            && $this->isPositiveQuantity($trade)
        ) {
            $entry = (string) $trade->entry_price;
            $exit  = (string) $trade->exit_price;
            $pnl   = (string) $trade->pnl;

            $exitVsEntry = bccomp($exit, $entry, 8); // 1 if exit>entry, -1 if exit<entry, 0 if equal
            $pnlSign     = bccomp($pnl, '0', 8);     // 1 if pnl>0, -1 if pnl<0, 0 if zero

            $expectedSign = match ($trade->side) {
                TradeSide::Buy  => $exitVsEntry,    // long: pnl follows exit-entry direction
                TradeSide::Sell => -$exitVsEntry,   // short: pnl is inverse
            };

            // Only flag when signs concretely disagree (skip zero cases — breakeven is ambiguous)
            if ($pnlSign !== 0 && $expectedSign !== 0 && $pnlSign !== $expectedSign) {
                $anomalies[] = new MigrationAnomaly(
                    AnomalyKind::DirectionPnlDisagreement,
                    "Trade #{$trade->id} side={$trade->side->value} entry={$entry} exit={$exit} pnl={$pnl} — pnl sign disagrees with side+price direction",
                );
            }
        }

        return $anomalies;
    }

    private function inferDirection(Trade $trade): ?Direction
    {
        return match ($trade->side) {
            TradeSide::Buy  => Direction::Long,
            TradeSide::Sell => Direction::Short,
            default         => null,
        };
    }

    private function mapStatus(Trade $trade): ?ExecutionStatus
    {
        return match ($trade->status) {
            TradeStatus::Open      => ExecutionStatus::Open,
            TradeStatus::Closed    => ExecutionStatus::Closed,
            TradeStatus::Cancelled => ExecutionStatus::Cancelled,
            default                => null,
        };
    }

    private function isPositiveQuantity(Trade $trade): bool
    {
        if ($trade->quantity === null) {
            return false;
        }

        return bccomp((string) $trade->quantity, '0', 8) > 0;
    }
}
