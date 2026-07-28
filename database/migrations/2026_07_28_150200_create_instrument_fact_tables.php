<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Slice 01, step 1c — the fact plane. Every fact keys on `instrument_id`, which is the frozen
 * model's central rule: A FACT BELONGS TO EXACTLY ONE ENTITY — THE THING IT IS ABOUT.
 *
 * That rule is what the current warehouse violates. Ask "where does NIFTY JUL FUT's open interest
 * live?" today and the answer is `option_chain_captures.future_oi` — a futures instrument's fact on
 * an OPTIONS snapshot, which is why AUG and SEP futures have no OI anywhere at all. These two tables
 * are where that stops.
 *
 * TIMEBASE — `ts_utc` is `DATETIME`, never `TIMESTAMP`. MySQL reinterprets `TIMESTAMP` by the
 * connection's session time zone; that is precisely the mechanism that shifted candles +5:30 between
 * prod (system tz UTC) and this dev box (system tz IST) and left chains and bars unjoinable. A
 * `DATETIME` cannot suffer that class of bug, structurally, whatever timezone the connection is in.
 *
 * KEYS — no surrogate id. Both tables have a natural key, and on a multi-million-row fact table a
 * surrogate buys nothing while costing 8 bytes plus an index. Under InnoDB the primary key is the
 * clustered index, so PK (instrument_id, granularity, ts_utc) stores one instrument's series
 * physically contiguous in time order — exactly the dominant read ("give me NIFTY m1 for this
 * range"). It is also partition-ready: every unique key already contains the partition column.
 *
 * PARTITIONING is deliberately NOT applied yet. This slice writes ~5M rows/year, where partitioning
 * is pure overhead. The keys are shaped so `ALTER TABLE … PARTITION BY RANGE COLUMNS (ts_utc)` is a
 * later, non-breaking change — see MARKET_DOMAIN_SCHEMA.md §7 for the volume analysis that decides
 * when.
 *
 * No foreign keys: MySQL forbids them on partitioned tables, and these are designed to be
 * partitioned. Integrity is enforced at the single ingest chokepoint instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        // OHLCV. m1 is the single source of truth; higher granularities are DERIVED and rebuildable —
        // never hand-maintained, which is how NIFTY m15 came to stop six days before m1 did.
        Schema::create('instrument_bars', function (Blueprint $table) {
            $table->unsignedBigInteger('instrument_id');
            $table->string('granularity', 8);            // m1 | m5 | m15 | h1 | h4 | d1
            $table->dateTime('ts_utc');                  // bar OPEN instant, UTC
            $table->decimal('open', 18, 6);
            $table->decimal('high', 18, 6);
            $table->decimal('low', 18, 6);
            $table->decimal('close', 18, 6);
            $table->unsignedBigInteger('volume')->nullable();
            $table->unsignedBigInteger('open_interest')->nullable();   // derivatives only
            $table->string('provider', 24);
            $table->unsignedTinyInteger('grade')->default(0);          // live > repaired > derived
            $table->unsignedSmallInteger('revision')->default(0);
            $table->timestamps();

            $table->primary(['instrument_id', 'granularity', 'ts_utc'], 'instrument_bars_pk');
            $table->index(['granularity', 'ts_utc'], 'instrument_bars_scan_idx');
        });

        // Point-in-time quotes. This is where futures OPEN INTEREST lands: SmartAPI's getCandleData
        // carries no OI ("openInterest stays null" — SmartApiMarketDataProvider), so OI, depth and the
        // circuit band must come from a quote poll rather than the candle API. That is why this slice
        // needs two fact streams rather than one.
        Schema::create('instrument_quotes', function (Blueprint $table) {
            $table->unsignedBigInteger('instrument_id');
            $table->dateTime('ts_utc');                  // venue time of the observation
            $table->string('provider', 24);
            $table->decimal('ltp', 18, 6)->nullable();
            $table->decimal('bid', 18, 6)->nullable();
            $table->decimal('ask', 18, 6)->nullable();
            $table->unsignedInteger('bid_qty')->nullable();
            $table->unsignedInteger('ask_qty')->nullable();
            $table->unsignedBigInteger('volume')->nullable();
            $table->unsignedBigInteger('open_interest')->nullable();
            $table->decimal('lower_circuit', 18, 6)->nullable();
            $table->decimal('upper_circuit', 18, 6)->nullable();
            $table->json('depth')->nullable();           // read whole, never queried by level
            // Simultaneity is RECORDED, never inferred — required for cross-sectional captures
            // (an option board), optional for longitudinal ones. Nullable for that reason.
            $table->unsignedBigInteger('observation_id')->nullable();
            $table->timestamps();

            $table->primary(['instrument_id', 'ts_utc', 'provider'], 'instrument_quotes_pk');
            $table->index('observation_id', 'instrument_quotes_observation_idx');
            $table->index(['instrument_id', 'ts_utc'], 'instrument_quotes_latest_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instrument_quotes');
        Schema::dropIfExists('instrument_bars');
    }
};
