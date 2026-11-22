<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Sentinel's own candle copy goes (owner 22 Nov 2026: "no garbage"): every 1- and 15-minute CoinDCX candle is in
 * instrument_bars (proven per market in SQL: all present; the only differences the 86 minutes where the live
 * recording's copy stands), Sentinel reads the store, and the daily archive ingest writes it through BarWriter —
 * archive-vs-store differences are recorded as archive_conflict quality findings. sentinel_candle_observations (its
 * conflict ledger, empty) goes with it. Their append-only triggers drop with the tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('sentinel_candle_observations');
        Schema::dropIfExists('sentinel_raw_candles');
    }

    public function down(): void
    {
        // Superseded by instrument_bars; not recreated.
    }
};
