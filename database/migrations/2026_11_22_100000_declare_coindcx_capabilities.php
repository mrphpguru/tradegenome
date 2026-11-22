<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What CoinDCX can and cannot serve (docs/api-work/14 P1). Declaration only — the instruments are onboarded by
 * `marketdata:onboard-coindcx`, an operational decision, not a schema change.
 *
 * Bars and trades are what Sentinel has read from CoinDCX since October; they are not yet certified through the
 * canonical path (P2 / P3), hence unverified. Indian venues are declared UNSUPPORTED so the router never asks CoinDCX
 * for an NSE / BSE / MCX instrument.
 */
return new class extends Migration
{
    private const CAPABILITIES = [
        ['fact_type' => 'bars', 'venue_code' => 'COINDCX', 'is_supported' => true, 'is_verified' => false,
            'notes' => '1-minute candles, read by Sentinel since Oct 2026; canonical path from api-work 14 P3'],
        ['fact_type' => 'quotes', 'venue_code' => 'COINDCX', 'is_supported' => true, 'is_verified' => false,
            'notes' => 'last price / bid / ask; not certified through the canonical path'],
        ['fact_type' => 'trades', 'venue_code' => 'COINDCX', 'is_supported' => true, 'is_verified' => false,
            'notes' => 'public trade stream (Sentinel live price relay, display only)'],
        ['fact_type' => 'option_chain', 'venue_code' => '*', 'is_supported' => false, 'is_verified' => true,
            'notes' => 'CoinDCX lists no options'],
    ];

    public function up(): void
    {
        $now = now();
        $rows = self::CAPABILITIES;
        foreach (['NSE', 'BSE', 'MCX'] as $venue) {
            $rows[] = ['fact_type' => 'bars', 'venue_code' => $venue, 'is_supported' => false,
                'is_verified' => true, 'notes' => 'CoinDCX lists no Indian exchange instruments'];
        }
        foreach ($rows as $row) {
            DB::table('provider_capabilities')->updateOrInsert(
                ['provider' => 'coindcx', 'fact_type' => $row['fact_type'], 'venue_code' => $row['venue_code']],
                $row + ['created_at' => $now, 'updated_at' => $now],
            );
        }
    }

    public function down(): void
    {
        DB::table('provider_capabilities')->where('provider', 'coindcx')->delete();
    }
};
