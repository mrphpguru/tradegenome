<?php

namespace App\Domain\BrokerFeed\Providers\SmartApi;

use App\Domain\BrokerImport\DTOs\NormalizedRow;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Maps SmartAPI position-book rows onto the IMP-1 `NormalizedRow`, so feed
 * data flows into the exact same composition + materialization path as a
 * Kotak Neo CSV (KotakNeoPositionsParser). Only closed round-trips
 * (netqty == 0) are emitted, mirroring the IMP-1 "CLOSE" filter.
 *
 * SmartAPI exposes option structure as discrete fields (symbolname,
 * optiontype, expirydate), so no symbol-string parsing is needed. Strike
 * scaling is left unmapped in this slice until confirmed against a live
 * Trading-API position book.
 */
final class SmartApiPositionNormalizer
{
    /**
     * @param array<int, array<string, mixed>> $positions
     * @return array<int, NormalizedRow>
     */
    public function normalize(array $positions, CarbonImmutable $referenceDate): array
    {
        $rows = [];

        foreach ($positions as $position) {
            $netQty = (int) ($position['netqty'] ?? 0);
            if ($netQty !== 0) {
                continue; // still open — not a completed round-trip yet
            }

            $buyQty = (int) ($position['buyqty'] ?? 0);
            $sellQty = (int) ($position['sellqty'] ?? 0);
            if ($buyQty === 0 && $sellQty === 0) {
                continue;
            }

            $rows[] = new NormalizedRow(
                symbolRaw: (string) ($position['tradingsymbol'] ?? ''),
                underlying: isset($position['symbolname']) ? (string) $position['symbolname'] : null,
                strike: null,
                optType: $this->optType($position['optiontype'] ?? null),
                expiry: $this->parseExpiry($position['expirydate'] ?? null),
                exchange: $this->normalizeExchange((string) ($position['exchange'] ?? '')),
                product: (string) ($position['producttype'] ?? ''),
                buyQty: $buyQty,
                buyAvgPrice: $this->decimal($position['buyavgprice'] ?? '0'),
                sellQty: $sellQty,
                sellAvgPrice: $this->decimal($position['sellavgprice'] ?? '0'),
                realizedPnl: $this->decimal($position['realised'] ?? ($position['pnl'] ?? '0')),
                status: 'CLOSE',
                unparseable: false,
            );
        }

        return $rows;
    }

    private function optType(mixed $value): ?string
    {
        $upper = strtoupper(trim((string) $value));

        return in_array($upper, ['CE', 'PE'], true) ? $upper : null;
    }

    private function parseExpiry(mixed $value): ?CarbonImmutable
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * SmartAPI exchange codes → the {NSE, MCX, BSE} vocabulary the IMP-1
     * importer uses for market mapping and session-time fallback.
     */
    private function normalizeExchange(string $exchange): string
    {
        return match (strtoupper(trim($exchange))) {
            'MCX'          => 'MCX',
            'BSE', 'BFO'   => 'BSE',
            default        => 'NSE', // NSE, NFO, CDS
        };
    }

    private function decimal(mixed $value): string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
    }
}
