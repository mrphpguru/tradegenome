<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes futures quotes stored under five CONTRACTS THAT HAD EXPIRED (owner 27 Nov 2026: "fix the two problems").
 * After expiry the broker reused their tokens (SmartAPI gave them to MIDCPNIFTY Jan-2027 options and an HDFCAMC option),
 * so every row after the contract's expiry (15:30 IST = 10:00 UTC on expiry day) is another instrument's price under
 * the wrong name: 52,198 rows on the T40. Saved first, whole, to
 * storage/backups/2026-11-27_wrong_contract_quotes.jsonl.gz; `down` puts them back from that file.
 */
return new class extends Migration
{
    private const CONTRACTS = [
        'NSE:NIFTY:FUT:20260825', 'NSE:BANKNIFTY:FUT:20260825', 'NSE:FINNIFTY:FUT:20260825',
        'NSE:MIDCPNIFTY:FUT:20260825', 'BSE:SENSEX:FUT:20260827',
    ];

    private const BACKUP = 'backups/2026-11-27_wrong_contract_quotes.jsonl.gz';

    public function up(): void
    {
        foreach (DB::table('instruments')->whereIn('canonical_key', self::CONTRACTS)->get(['id', 'expiry_date']) as $i) {
            DB::table('instrument_quotes')->where('instrument_id', $i->id)
                ->where('ts_utc', '>', substr((string) $i->expiry_date, 0, 10).' 10:00:00')->delete();
        }
    }

    public function down(): void
    {
        $path = storage_path(self::BACKUP);
        if (! is_file($path)) {
            return;  // no backup on this machine: nothing was removed here from a copy we hold
        }
        $in = gzopen($path, 'r');
        $batch = [];
        while (($line = gzgets($in)) !== false) {
            $row = json_decode($line, true);
            unset($row['canonical_key']);
            $batch[] = $row;
            if (count($batch) === 1000) {
                DB::table('instrument_quotes')->insertOrIgnore($batch);
                $batch = [];
            }
        }
        $batch && DB::table('instrument_quotes')->insertOrIgnore($batch);
        gzclose($in);
    }
};
