<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One granularity vocabulary project-wide: `m1`, `m15`, `h1`, `d1`.
 *
 * `collection_policies.granularity` stored the Timeframe enum's old spelling (`1m`) while every
 * fact table stores the other (`m1`). That split was not cosmetic — it cost two silent production
 * bugs: a policy's `1m` written straight into `instrument_bars.granularity` (which would have
 * split each series across two tokens), and a watermark lookup querying `1m` against rows stored
 * as `m1`, matching nothing, so every sync cold-started and re-fetched five days every minute.
 *
 * The enum now spells granularity the same way the fact tables do, so the stored policy values
 * have to follow or `Timeframe::tryFrom()` returns null and the policy is skipped as unhonourable.
 */
return new class extends Migration
{
    /** old spelling => canonical spelling */
    private const MAP = [
        '1m' => 'm1', '3m' => 'm3', '5m' => 'm5', '15m' => 'm15',
        '30m' => 'm30', '1h' => 'h1', '4h' => 'h4', '1d' => 'd1',
    ];

    public function up(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::table('collection_policies')->where('granularity', $old)->update(['granularity' => $new]);
        }
    }

    public function down(): void
    {
        foreach (self::MAP as $old => $new) {
            DB::table('collection_policies')->where('granularity', $new)->update(['granularity' => $old]);
        }
    }
};
