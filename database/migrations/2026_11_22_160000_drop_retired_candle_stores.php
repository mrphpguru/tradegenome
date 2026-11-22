<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The retired candle stores go (owner 22 Nov 2026: "no garbage"), after everything attributable was copied into
 * instrument_bars through BarWriter (market:backfill-bars, 42,252 rows incl. BANKNIFTY / FINNIFTY / MIDCPNIFTY /
 * SENSEX / INDIAVIX history):
 *
 *   - market_candles — the pre-canonical store (write-blocked since Aug 2026). What was never attributable to a
 *     real contract (the MCX 'front' series 8–30 Jul 2026, ~52k rows, and 470 NIFTY F&O rows with no contract) was
 *     deleted by the owner's decision, not migrated;
 *   - forex_candles — the retired Twelve Data warehouse (empty);
 *   - data_gaps — the gap ledger of the retired candle-sync lane (empty).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('market_candles');
        Schema::dropIfExists('forex_candles');
        Schema::dropIfExists('data_gaps');
    }

    public function down(): void
    {
        // Retired with their code; not recreated.
    }
};
