<?php

namespace App\Domain\BrokerImport\Symbols;

use App\Domain\BrokerImport\DTOs\ParsedSymbol;
use Carbon\CarbonImmutable;

/**
 * Parses the contract-description format printed on Kotak Neo contract
 * notes (distinct from the Positions-CSV symbol handled by
 * NseOptionSymbolParser):
 *
 *     OPTIDX NIFTY 26/MAY/26 23600 CE            (NSE index option)
 *     OPTFUT NATURALGAS 22/MAY/26 300 CE-MCX     (MCX commodity option)
 *
 * Segment prefix: OPTIDX (index) / OPTFUT (commodity) / OPTSTK (stock).
 * Type CE→CALL, PE→PUT. The expiry year is explicit (2-digit) so no
 * reference date is needed to resolve it. Exchange is taken from a
 * trailing `-MCX` suffix when present, else inferred from the segment
 * (OPTFUT⇒MCX, otherwise NSE); the parser that reads the row also has
 * the authoritative exchange from the fill's exchange prefix.
 */
final class KotakContractSymbolParser
{
    private const MONTHS = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4,
        'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8,
        'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
    ];

    private const SEGMENTS = ['OPTIDX', 'OPTFUT', 'OPTSTK'];

    public function parse(string $contract, ?CarbonImmutable $referenceDate = null): ?ParsedSymbol
    {
        $tokens = preg_split('/\s+/', trim($contract));
        if ($tokens === false || count($tokens) !== 5) {
            return null;
        }

        [$segment, $underlying, $date, $strike, $type] = $tokens;

        $segment = strtoupper($segment);
        if (! in_array($segment, self::SEGMENTS, true)) {
            return null;
        }

        if (! preg_match('/^[A-Z][A-Z0-9]*$/', strtoupper($underlying))) {
            return null;
        }

        if (! ctype_digit($strike)) {
            return null;
        }

        // Type may carry a trailing exchange suffix, e.g. "CE-MCX".
        $exchangeSuffix = null;
        if (str_contains($type, '-')) {
            [$type, $exchangeSuffix] = explode('-', $type, 2);
        }

        $optType = match (strtoupper($type)) {
            'CE' => 'CALL',
            'PE' => 'PUT',
            default => null,
        };
        if ($optType === null) {
            return null;
        }

        $expiry = $this->parseExpiry($date, $referenceDate);
        if ($expiry === null) {
            return null;
        }

        $exchange = $exchangeSuffix !== null
            ? strtoupper($exchangeSuffix)
            : ($segment === 'OPTFUT' ? 'MCX' : 'NSE');

        return new ParsedSymbol(
            underlying: strtoupper($underlying),
            strike: (int) $strike,
            optType: $optType,
            expiry: $expiry,
            exchange: $exchange,
        );
    }

    private function parseExpiry(string $date, ?CarbonImmutable $referenceDate): ?CarbonImmutable
    {
        // DD/MMM/YY — e.g. 26/MAY/26
        if (! preg_match('#^(\d{1,2})/([A-Za-z]{3})/(\d{2})$#', $date, $m)) {
            return null;
        }

        $day = (int) $m[1];
        $month = self::MONTHS[strtoupper($m[2])] ?? null;
        if ($month === null) {
            return null;
        }

        $timezone = $referenceDate?->timezone ?? 'Asia/Kolkata';

        try {
            return CarbonImmutable::create(2000 + (int) $m[3], $month, $day, 15, 30, 0, $timezone);
        } catch (\Throwable) {
            return null;
        }
    }
}
