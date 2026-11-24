<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner's yes, 24 Nov 2026 (Guru Nanak Jayanti): NSE/BSE closed, MCX morning closed. Before the holiday rule went live,
 * capture stored 161 boards 09:00–09:20 IST that only repeat 23 Nov's closing prices (no contract's price moved). They
 * are removed with their strikes, commentary and the 9 "opening baselines" taken from them (MCX's real opening is the
 * 17:00 evening session). Saved first: storage/bot-sentinel/archive/2026-11-24-holiday-frozen-boards-removed.sql.
 * Only boards in that window of a contract whose price never moved are touched, so it is safe on any database.
 */
return new class extends Migration
{
    public function up(): void
    {
        $window = fn ($q) => $q->where('captured_at', '>=', '2026-11-24 03:30:00')->where('captured_at', '<', '2026-11-24 04:00:00')
            ->where('source', '!=', 'bhavcopy');
        $frozen = DB::table('option_chain_captures')->where($window)->select('underlying', 'expiry_date')
            ->groupBy('underlying', 'expiry_date')->havingRaw('COUNT(DISTINCT future_ref) = 1')->get();
        foreach ($frozen as $f) {
            $ids = DB::table('option_chain_captures')->where($window)->where('underlying', $f->underlying)
                ->where('expiry_date', $f->expiry_date)->pluck('id');
            DB::transaction(function () use ($ids) {
                foreach ($ids->chunk(50) as $chunk) {
                    DB::table('option_chain_daily_baselines')->whereIn('capture_id', $chunk)->delete();
                    DB::table('option_chain_commentary_snapshots')->whereIn('capture_id', $chunk)->delete();
                    DB::table('option_chain_pattern_occurrences')->whereIn('capture_id', $chunk)->delete();
                    DB::table('option_chain_strikes')->whereIn('capture_id', $chunk)->delete();
                    DB::table('option_chain_captures')->whereIn('id', $chunk)->delete();
                }
            });
        }
    }

    public function down(): void
    {
        // restore from storage/bot-sentinel/archive/2026-11-24-holiday-frozen-boards-removed.sql if ever needed
    }
};
