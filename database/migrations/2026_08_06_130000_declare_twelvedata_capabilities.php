<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What Twelve Data can and cannot serve. Declaration only — no instrument is onboarded here.
 *
 * Indian venues are declared UNSUPPORTED rather than left unknown. The router treats an absent row
 * as "not established, still try", which is right for a source whose reach is merely undocumented —
 * but this vendor's NSE/BSE/MCX derivative coverage is unestablished in a different way: it might
 * answer, with data of unknown provenance, for a contract SmartAPI already covers. An explicit 0
 * keeps it off Indian instruments until someone certifies it.
 */
return new class extends Migration
{
    private const CAPABILITIES = [
        ['fact_type' => 'bars', 'venue_code' => '*', 'is_supported' => true, 'is_verified' => true,
            'notes' => 'time_series; certified end-to-end 2026-08-06 for forex, US equity and crypto'],
        ['fact_type' => 'quotes', 'venue_code' => '*', 'is_supported' => true, 'is_verified' => false,
            'notes' => 'TwelveDataQuoteProvider exists; not certified through the canonical path'],
        ['fact_type' => 'open_interest', 'venue_code' => '*', 'is_supported' => false, 'is_verified' => true,
            'notes' => 'time_series returns no open interest for any asset class'],
    ];

    public function up(): void
    {
        $now = now();
        $rows = self::CAPABILITIES;

        foreach (['NSE', 'BSE', 'MCX'] as $venue) {
            $rows[] = ['fact_type' => 'bars', 'venue_code' => $venue, 'is_supported' => false,
                'is_verified' => false, 'notes' => 'Indian coverage unestablished — not a fallback for Indian instruments'];
        }

        foreach ($rows as $row) {
            DB::table('provider_capabilities')->updateOrInsert(
                ['provider' => 'twelvedata', 'fact_type' => $row['fact_type'], 'venue_code' => $row['venue_code']],
                $row + ['created_at' => $now, 'updated_at' => $now],
            );
        }
    }

    public function down(): void
    {
        DB::table('provider_capabilities')->where('provider', 'twelvedata')->delete();
    }
};
