<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 1 (docs/audit/2026-07-27-market-data-warehouse-audit.md, F2) — the candle timebase fix.
 *
 * `market_candles.ts` is a `TIMESTAMP` holding IST wall-clock, not UTC, despite D7
 * (docs/api-work/03_OPEN_DECISIONS.md) approving UTC storage back on 2026-06-28. Verified
 * empirically 2026-07-28 by cross-referencing against `option_chain_captures.captured_at`
 * (confirmed true UTC) for the same real market instant, across BOTH writers:
 *   - NIFTY 2026-07-24: candle ts=09:15:00 (close≈23692) vs capture captured_at=03:45:00
 *     (future_ref≈23710) — same instant, 5h30m apart.
 *   - GOLD  2026-07-24 (kotak_capture_derived): candle ts=09:50:00 (open=141828) vs capture
 *     captured_at≈04:17-04:20 (future_ref≈141845) — same instant, 5h30m apart.
 * `true_utc = ts - 5:30` holds uniformly across both current writers (smartapi_historical via
 * Carbon retaining SmartAPI's +05:30 ISO offset but never converted before storage;
 * kotak_capture_derived via DeriveCandlesFromCapturesCommand deliberately matching the same
 * — wrong — convention to stay internally consistent).
 *
 * Additive only, per the "irreversibility first" migration rule: new `ts_utc` DATETIME column,
 * backfilled from every existing row. `ts` is left untouched — same values, same TIMESTAMP type,
 * zero behavior change for anything still reading it. Writers now populate `ts_utc` correctly
 * going forward (CandleWriter, DeriveCandlesFromCapturesCommand). Reads cut over to `ts_utc` in
 * a later pass, once `db:pull`'s round-trip equality test has proven it stable across environments
 * — `ts` is not dropped here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            $table->dateTime('ts_utc')->nullable()->after('ts');
        });

        // Portable across MySQL (prod) and SQLite (tests, per phpunit.xml) — same -5:30 transform,
        // driver-appropriate syntax.
        DB::statement(DB::connection()->getDriverName() === 'sqlite'
            ? "UPDATE market_candles SET ts_utc = datetime(ts, '-330 minutes') WHERE ts_utc IS NULL"
            : 'UPDATE market_candles SET ts_utc = DATE_SUB(ts, INTERVAL 330 MINUTE) WHERE ts_utc IS NULL');

        Schema::table('market_candles', function (Blueprint $table) {
            $table->index(['instrument', 'granularity', 'ts_utc'], 'market_candles_ts_utc_idx');
        });
    }

    public function down(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            $table->dropIndex('market_candles_ts_utc_idx');
            $table->dropColumn('ts_utc');
        });
    }
};
