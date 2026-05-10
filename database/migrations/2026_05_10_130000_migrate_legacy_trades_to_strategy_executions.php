<?php

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Trades\Enums\TradeSide;
use App\Domain\Trades\Enums\TradeStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DRAFT — Phase 5 cutover migration.
 *
 * Converts legacy `trades` rows into `strategy_executions` + `trade_legs`,
 * and repoints `trade_screenshots` to the new execution model.
 *
 * Per-user mapping:
 *   - One "Legacy Migrated Trades" Strategy (created if missing).
 *   - One v1 StrategyVersion (active) on that strategy.
 *   - One StrategyExecution per trade.
 *
 * Trade → execution status:
 *   open      → Open      (entry leg only)
 *   closed    → Closed    (entry + exit legs, realized_pnl from trade.pnl)
 *   cancelled → Cancelled (no legs)
 *
 * Direction:  trade.side=buy  → Direction::Long  ; sell → Short
 * Leg sides:  long execution  → Buy  entry / Sell exit
 *             short execution → Sell entry / Buy  exit
 *
 * --- Before running ---
 * 1. Take a database backup. This migration is one-way; down() is intentionally
 *    a destructive no-op (see below).
 * 2. Verify legs/realized_pnl on a copy of production first — the legs are
 *    synthesized from trade.entry_price / exit_price; if any production trades
 *    used multi-fill data not captured by the flat row, that detail is lost.
 * 3. After this runs cleanly, follow up with the cleanup migration that drops
 *    `trades.trade_id` from `trade_screenshots` and the `trades` table itself.
 */
return new class extends Migration
{
    private const STRATEGY_NAME = 'Legacy Migrated Trades';

    public function up(): void
    {
        // Idempotence guard: bail if anything looks like the migration ran already.
        if (DB::table('strategies')->where('name', self::STRATEGY_NAME)->exists()) {
            return;
        }

        // 1) Add a temporary correlation column so we can backfill screenshots
        //    and verify post-migration without keeping an in-PHP map.
        Schema::table('strategy_executions', function ($table): void {
            $table->unsignedBigInteger('legacy_trade_id')->nullable()->after('backtest_run_id');
            $table->index('legacy_trade_id', 'strategy_executions_legacy_trade_id_idx');
        });

        Schema::table('trade_screenshots', function ($table): void {
            $table->foreignId('strategy_execution_id')
                ->nullable()
                ->after('id')
                ->constrained('strategy_executions')
                ->cascadeOnDelete();
            $table->index('strategy_execution_id', 'trade_screenshots_strategy_execution_id_idx');
        });

        DB::transaction(function (): void {
            $this->convertTrades();
            $this->backfillScreenshots();
        });

        // The temporary correlation column stays until the cleanup migration
        // (next step in Phase 5) verifies row counts and drops it alongside
        // trade_screenshots.trade_id and the trades table itself.
    }

    public function down(): void
    {
        // INTENTIONALLY DESTRUCTIVE NO-OP.
        // Reversing this migration would mean deleting every execution + leg created
        // here, then resurrecting trades from the temp column — but trades may have
        // been further mutated downstream. Restore from the pre-migration backup
        // instead. If you need a softer rollback, add it deliberately, not by
        // assuming this down() will do something safe.
        throw new RuntimeException(
            'Legacy trade cutover is one-way. Restore from backup to roll back.'
        );
    }

    private function convertTrades(): void
    {
        $userIds = DB::table('trades')->select('user_id')->distinct()->pluck('user_id');

        foreach ($userIds as $userId) {
            $strategyId = $this->ensureLegacyStrategy((int) $userId);
            $versionId  = $this->ensureLegacyVersion($strategyId);

            DB::table('trades')
                ->where('user_id', $userId)
                ->orderBy('id')
                ->chunkById(500, function ($trades) use ($userId, $versionId): void {
                    foreach ($trades as $trade) {
                        $this->convertTrade($trade, (int) $userId, $versionId);
                    }
                });
        }
    }

    private function convertTrade(object $trade, int $userId, int $versionId): void
    {
        $tradeSide   = TradeSide::from($trade->side);
        $tradeStatus = TradeStatus::from($trade->status);

        $direction = match ($tradeSide) {
            TradeSide::Buy  => Direction::Long,
            TradeSide::Sell => Direction::Short,
        };

        $execStatus = match ($tradeStatus) {
            TradeStatus::Open      => ExecutionStatus::Open,
            TradeStatus::Closed    => ExecutionStatus::Closed,
            TradeStatus::Cancelled => ExecutionStatus::Cancelled,
        };

        $now = now();

        $executionId = DB::table('strategy_executions')->insertGetId([
            'user_id'              => $userId,
            'strategy_version_id'  => $versionId,
            'execution_group_id'   => null,
            'symbol'               => $trade->symbol,
            'market'               => $trade->market,
            'direction'            => $direction->value,
            'session_type'         => null,
            'market_regime'        => null,
            'execution_environment'=> ExecutionEnvironment::Live->value,
            'planned_quantity'     => $trade->quantity,
            'planned_entry'        => $trade->entry_price,
            'planned_stop'         => $trade->stop_loss,
            'planned_target'       => $trade->take_profit,
            'realized_pnl'         => $tradeStatus === TradeStatus::Closed ? $trade->pnl : null,
            'realized_r'           => null, // not derivable from flat trades — leave for AI/audit pass
            'status'               => $execStatus->value,
            'planned_at'           => $trade->opened_at, // best approximation: plan == open for legacy
            'opened_at'            => $tradeStatus === TradeStatus::Cancelled ? null : $trade->opened_at,
            'closed_at'            => $tradeStatus === TradeStatus::Closed ? $trade->closed_at : null,
            'legacy_trade_id'      => $trade->id,
            'created_at'           => $trade->created_at,
            'updated_at'           => $now,
        ]);

        if ($tradeStatus === TradeStatus::Cancelled) {
            return;
        }

        $entrySide = $direction === Direction::Long ? LegSide::Buy : LegSide::Sell;

        DB::table('trade_legs')->insert([
            'strategy_execution_id' => $executionId,
            'kind'                  => LegKind::Entry->value,
            'side'                  => $entrySide->value,
            'quantity'              => $trade->quantity,
            'price'                 => $trade->entry_price,
            'fees'                  => null,
            'executed_at'           => $trade->opened_at,
            'broker_order_id'       => null,
            'notes'                 => 'Synthesized from legacy trade #'.$trade->id,
            'created_at'            => $now,
            'updated_at'            => $now,
        ]);

        if ($tradeStatus === TradeStatus::Closed) {
            $exitSide = $direction === Direction::Long ? LegSide::Sell : LegSide::Buy;

            DB::table('trade_legs')->insert([
                'strategy_execution_id' => $executionId,
                'kind'                  => LegKind::Exit->value,
                'side'                  => $exitSide->value,
                'quantity'              => $trade->quantity,
                'price'                 => $trade->exit_price,
                'fees'                  => null,
                'executed_at'           => $trade->closed_at,
                'broker_order_id'       => null,
                'notes'                 => 'Synthesized from legacy trade #'.$trade->id,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
        }
    }

    private function backfillScreenshots(): void
    {
        // Single SQL update via correlated subquery — fast even on large datasets.
        DB::statement('
            UPDATE trade_screenshots
            SET strategy_execution_id = (
                SELECT id FROM strategy_executions
                WHERE strategy_executions.legacy_trade_id = trade_screenshots.trade_id
                LIMIT 1
            )
            WHERE strategy_execution_id IS NULL
        ');

        // Sanity check: every screenshot with a legacy trade_id must now have an execution.
        $orphans = DB::table('trade_screenshots')
            ->whereNotNull('trade_id')
            ->whereNull('strategy_execution_id')
            ->count();

        if ($orphans > 0) {
            throw new RuntimeException(
                "Trade screenshot backfill left {$orphans} orphan(s). Aborting — investigate before retry."
            );
        }
    }

    private function ensureLegacyStrategy(int $userId): int
    {
        $existing = DB::table('strategies')
            ->where('user_id', $userId)
            ->where('name', self::STRATEGY_NAME)
            ->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        $now = now();

        return (int) DB::table('strategies')->insertGetId([
            'user_id'     => $userId,
            'name'        => self::STRATEGY_NAME,
            'description' => 'Auto-created during legacy trade cutover. Holds executions migrated from the flat trades table.',
            'archived_at' => null,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }

    private function ensureLegacyVersion(int $strategyId): int
    {
        $existing = DB::table('strategy_versions')
            ->where('strategy_id', $strategyId)
            ->where('version_number', 1)
            ->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        $now = now();

        return (int) DB::table('strategy_versions')->insertGetId([
            'strategy_id'    => $strategyId,
            'version_number' => 1,
            'entry_rules'    => null,
            'exit_rules'     => null,
            'risk_rules'     => null,
            'timeframe'      => null,
            'markets'        => null,
            'notes'          => 'Implicit version for legacy migrated trades.',
            'is_active'      => true,
            'effective_from' => $now,
            'created_at'     => $now,
            'updated_at'     => $now,
        ]);
    }
};
