<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner's yes, 24 Nov 2026: on 23 Nov 14:49 IST a deploy rebuilt the config cache mid-minute and that minute ran on
 * Kotak AND SmartAPI, storing two boards for 8 (underlying, expiry, minute). The weaker / later board of each pair is
 * removed with its strikes and its pattern records (exact copies of the kept board's). Saved first in
 * storage/bot-sentinel/archive/2026-11-24-duplicate-captures-removed.sql. Matched on id AND underlying AND minute AND
 * broker, so it touches nothing on a database where those ids hold other rows. Capture now keeps one live board per
 * minute (OptionChainCaptureService::persist).
 */
return new class extends Migration
{
    private const ROWS = [
        [3003159, 'FINNIFTY', 'smartapi'], [3003164, 'MIDCPNIFTY', 'smartapi'],
        [3003161, 'NATURALGAS', 'smartapi'], [3003162, 'NATURALGAS', 'smartapi'],
        [3003168, 'CRUDEOIL', 'smartapi'], [3003169, 'CRUDEOIL', 'smartapi'],
        [3003172, 'GOLD', 'smartapi'], [3003174, 'SILVER', 'smartapi'],
    ];

    public function up(): void
    {
        foreach (self::ROWS as [$id, $underlying, $source]) {
            $match = DB::table('option_chain_captures')->where('id', $id)->where('underlying', $underlying)
                ->where('source', $source)->where('captured_at', '2026-11-23 09:19:00');
            if (! $match->exists()) {
                continue;
            }
            DB::transaction(function () use ($id, $match) {
                DB::table('option_chain_pattern_occurrences')->where('capture_id', $id)->delete();
                DB::table('option_chain_strikes')->where('capture_id', $id)->delete();
                $match->delete();
            });
        }
    }

    public function down(): void
    {
        // restore from storage/bot-sentinel/archive/2026-11-24-duplicate-captures-removed.sql if ever needed
    }
};
