<?php

namespace App\Domain\BrokerImport\Symbols;

use App\Domain\BrokerImport\DTOs\ParsedSymbol;
use Carbon\CarbonImmutable;

final class NseOptionSymbolParser
{
    private const MONTHS = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4,
        'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8,
        'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
    ];

    private const SUPPORTED_EXCHANGES = ['NSE', 'BSE', 'MCX'];

    public function parse(string $symbol, CarbonImmutable $referenceDate): ?ParsedSymbol
    {
        $tokens = preg_split('/\s+/', trim($symbol));
        if ($tokens === false || count($tokens) !== 6) {
            return null;
        }

        [$underlying, $strike, $optType, $day, $month, $exchange] = $tokens;

        if (! ctype_alpha($underlying)) return null;
        if (! ctype_digit($strike)) return null;
        if (! in_array($optType, ['CALL', 'PUT'], true)) return null;
        if (! ctype_digit($day) || (int) $day < 1 || (int) $day > 31) return null;

        $monthNum = self::MONTHS[strtoupper($month)] ?? null;
        if ($monthNum === null) return null;

        if (! in_array($exchange, self::SUPPORTED_EXCHANGES, true)) return null;

        $expiry = $this->resolveExpiry((int) $day, $monthNum, $referenceDate);
        if ($expiry === null) return null;

        return new ParsedSymbol(
            underlying: $underlying,
            strike: (int) $strike,
            optType: $optType,
            expiry: $expiry,
            exchange: $exchange,
        );
    }

    private function resolveExpiry(int $day, int $month, CarbonImmutable $referenceDate): ?CarbonImmutable
    {
        try {
            $candidate = CarbonImmutable::create($referenceDate->year, $month, $day, 15, 30, 0, $referenceDate->timezone);
        } catch (\Throwable) {
            return null;
        }

        if ($candidate === false) {
            return null;
        }

        if ($candidate->lessThan($referenceDate->startOfDay())) {
            $candidate = $candidate->addYear();
        }

        return $candidate;
    }
}
