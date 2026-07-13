<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Composite indexes so the Candles Data explorer can sort by an OHLCV(+OI) column without a
 * filesort over the whole filtered set. Each mirrors the existing (instrument, granularity, ts)
 * index: the leading (instrument, granularity) serves the common filter, and the trailing column
 * gives MySQL an ordered path for `ORDER BY <col>` (a stray `source`/`segment` filter is applied
 * on the scan). Sorting BANKNIFTY m1 by close went from ~5s (872k-row filesort) to instant.
 *
 * Guarded with hasIndex so it's safe to re-run and won't collide if an index was added out-of-band
 * (e.g. via ALTER TABLE on prod during a maintenance window).
 */
return new class extends Migration
{
    private const COLUMNS = ['open', 'high', 'low', 'close', 'volume', 'oi'];

    public function up(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            foreach (self::COLUMNS as $col) {
                $name = "market_candles_ig_{$col}_index";
                if (! Schema::hasIndex('market_candles', $name)) {
                    $table->index(['instrument', 'granularity', $col], $name);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('market_candles', function (Blueprint $table) {
            foreach (self::COLUMNS as $col) {
                $name = "market_candles_ig_{$col}_index";
                if (Schema::hasIndex('market_candles', $name)) {
                    $table->dropIndex($name);
                }
            }
        });
    }
};
