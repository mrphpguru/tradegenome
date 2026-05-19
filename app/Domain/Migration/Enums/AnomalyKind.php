<?php

namespace App\Domain\Migration\Enums;

/**
 * Anomaly types detected by MigrationPlanCalculator during dry-run.
 *
 * Any anomaly halts migration (decision of record §12 / §6 — strict
 * anomaly halting). The cases here are the full set of pre-migration
 * data-quality checks; new cases require an explicit decision about
 * whether they should halt or just warn.
 */
enum AnomalyKind: string
{
    case StatusOpenButExitSet         = 'status_open_but_exit_set';
    case StatusClosedButExitMissing   = 'status_closed_but_exit_missing';
    case StatusClosedButClosedAtMissing = 'status_closed_but_closed_at_missing';
    case QuantityZeroOrNull           = 'quantity_zero_or_null';
    case EntryPriceMissing            = 'entry_price_missing';
    case OpenedAtMissing              = 'opened_at_missing';
    case DirectionPnlDisagreement     = 'direction_pnl_disagreement';
    case PnlMissingOnClosedTrade      = 'pnl_missing_on_closed_trade';

    public function description(): string
    {
        return match ($this) {
            self::StatusOpenButExitSet         => 'Trade marked open but exit_price is set — status/data conflict.',
            self::StatusClosedButExitMissing   => 'Trade marked closed but exit_price is missing.',
            self::StatusClosedButClosedAtMissing => 'Trade marked closed but closed_at is missing.',
            self::QuantityZeroOrNull           => 'Trade quantity is zero or null — invalid for modern model.',
            self::EntryPriceMissing            => 'Entry price is missing — cannot construct entry leg.',
            self::OpenedAtMissing              => 'opened_at is missing — cannot place trade in timeline.',
            self::DirectionPnlDisagreement     => 'Inferred direction disagrees with realized P&L sign — likely data corruption.',
            self::PnlMissingOnClosedTrade      => 'Closed trade has no recorded P&L — historical record incomplete.',
        };
    }
}
