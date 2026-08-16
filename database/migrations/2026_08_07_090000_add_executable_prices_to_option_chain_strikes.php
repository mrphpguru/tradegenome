<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Best bid / ask and their sizes, per side, per strike — the difference between an option dataset
 * you can research and one you can only look at.
 *
 * `ce_ltp` / `pe_ltp` is a LAST TRADED price, and on an option board most strikes have not traded
 * recently: measured on NIFTY for 2026-08-06, 65% of CE strike-rows had zero volume in the capture
 * interval and 9% of all rows still quoted a non-zero LTP against no volume at all. Backtesting a
 * spread or a condor off those prices produces confident, wrong numbers — the far legs of exactly
 * those structures are the illiquid ones.
 *
 * Bid/ask is not backfillable. Every session captured without it is permanently un-researchable,
 * which is why this lands before anything that consumes it.
 *
 * Nullable throughout, because absence is real: a provider that does not report depth records NULL,
 * never a fabricated zero. A zero bid is a genuine market state (nobody is bidding); NULL means we
 * did not observe one. Collapsing those two would silently turn "unknown" into "worthless".
 */
return new class extends Migration
{
    private const PRICES = ['ce_bid', 'ce_ask', 'pe_bid', 'pe_ask'];

    private const SIZES = ['ce_bid_qty', 'ce_ask_qty', 'pe_bid_qty', 'pe_ask_qty'];

    public function up(): void
    {
        // ALGORITHM=INSTANT, deliberately and explicitly. This table is ~2.3GB over 24.6M rows, and
        // the default copy strategy would hold it for minutes while option capture runs every
        // minute against it — intraday option data is non-backfillable, so a stalled capture is
        // permanent data loss. INSTANT only records the new columns in the table's metadata and
        // rewrites nothing; existing rows keep reading as NULL.
        //
        // Requires MySQL 8.0.12+ (prod is 8.0.46). Under SQLite in tests, and on any engine that
        // cannot do this, fall back to the ordinary path — the tables there are empty.
        if (DB::getDriverName() === 'mysql') {
            $columns = [];
            foreach (self::PRICES as $column) {
                $columns[] = "ADD COLUMN `{$column}` DECIMAL(16,4) NULL";
            }
            foreach (self::SIZES as $column) {
                // INT UNSIGNED, not BIGINT: a best-level size is a few hundred thousand contracts
                // (72,280 on the NIFTY leg measured live), so 4.29 billion is ample and this halves
                // the per-row cost of the four size columns.
                $columns[] = "ADD COLUMN `{$column}` INT UNSIGNED NULL";
            }

            DB::statement('ALTER TABLE `option_chain_strikes` '.implode(', ', $columns).', ALGORITHM=INSTANT');

            return;
        }

        Schema::table('option_chain_strikes', function (Blueprint $table) {
            foreach (self::PRICES as $column) {
                $table->decimal($column, 16, 4)->nullable();
            }
            foreach (self::SIZES as $column) {
                $table->unsignedInteger($column)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('option_chain_strikes', function (Blueprint $table) {
            $table->dropColumn([...self::PRICES, ...self::SIZES]);
        });
    }
};
