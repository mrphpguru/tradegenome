<?php

namespace App\Domain\MarketData\Acquisition\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Records the funding rate of every CoinDCX perpetual we collect (contracts/venues/coindcx.json), from CoinDCX's public
 * futures prices (no key): `fr` = funding rate now, `efr` = the estimate for the next funding, `mp` = mark price.
 */
final class FundingRateRecorder
{
    public const VENUE = 'COINDCX';

    /** @return array{pairs: int, recorded: int, missing: list<string>} */
    public function record(?CarbonImmutable $at = null): array
    {
        $at = ($at ?? CarbonImmutable::now('UTC'))->startOfMinute();
        $reply = Http::timeout(20)->withHeaders(['User-Agent' => 'tradegenome-funding/1'])->get((string) config('marketdata.funding.url'));
        $rows = $reply->successful() ? $reply->json('prices') : null;
        if (! is_array($rows)) {
            throw new RuntimeException('CoinDCX prices: no reply ('.$reply->status().')');
        }
        $pairs = array_column(json_decode((string) file_get_contents(base_path('contracts/venues/coindcx.json')), true)['markets'], 'pair');
        $out = ['pairs' => count($pairs), 'recorded' => 0, 'missing' => []];
        foreach ($pairs as $pair) {
            $p = $rows[$pair] ?? null;
            if (! is_array($p) || ! isset($p['fr']) || ! is_numeric($p['fr'])) {
                $out['missing'][] = $pair;

                continue;
            }
            $out['recorded'] += DB::table('market_funding_rates')->insertOrIgnore([
                'venue' => self::VENUE, 'pair' => $pair, 'rate' => (string) $p['fr'],
                'estimated_rate' => is_numeric($p['efr'] ?? null) ? (string) $p['efr'] : null,
                'mark_price' => is_numeric($p['mp'] ?? null) ? (string) $p['mp'] : null,
                'captured_at' => $at, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $out;
    }
}
