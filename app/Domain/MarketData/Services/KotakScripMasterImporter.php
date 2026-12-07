<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;

/**
 * Maps Kotak scrip-master CSV rows onto instrument_master with source='kotak'.
 * Kotak's tokens (pSymbol) + segment names (pExchSeg: nse_cm/nse_fo/…) are stored
 * raw, because that is exactly what Kotak's Quotes API / websocket expect
 * ("nse_cm|<pSymbol>"). Idempotent upsert keyed by source+exchange+token.
 */
final class KotakScripMasterImporter
{
    public const SOURCE = 'kotak';

    /** NSE + BSE + MCX, cash + F&O (Kotak segment names). */
    public const DEFAULT_SEGMENTS = ['nse_cm', 'nse_fo', 'bse_cm', 'bse_fo', 'mcx_fo'];

    private const CHUNK = 1000;

    /**
     * @param  iterable<int, array<string, mixed>>  $rows  one segment's parsed CSV rows
     * @return int  number upserted
     */
    public function import(iterable $rows): int
    {
        $buffer = [];
        $count = 0;

        foreach ($rows as $row) {
            if (($row['pSymbol'] ?? '') === '' || ($row['pExchSeg'] ?? '') === '') {
                continue;
            }

            $buffer[] = $this->map($row);
            $count++;

            if (count($buffer) >= self::CHUNK) {
                $this->flush($buffer);
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $this->flush($buffer);
        }

        return $count;
    }

    /**
     * After a segment's import: its live rows (expiry today or later) not in the file just read (not touched since
     * $start) become inactive, so a superseded contract's old token is never quoted again. Null (nothing changed) when
     * the file looks short: fewer than half the live rows that were active — a cut download must never switch the
     * universe off. Expired contracts' rows are history and stay as they are.
     */
    public function retireMissing(string $segment, CarbonImmutable $start, int $imported): ?int
    {
        // only contracts still trading (or with no expiry): an expired contract's row is history, left as it is
        $q = fn () => InstrumentMaster::query()->where('source', self::SOURCE)->where('exchange', $segment)->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $start->setTimezone('Asia/Kolkata')->toDateString()));
        $active = $q()->count();
        if ($imported === 0 || $imported < $active / 2) {
            return null;
        }

        return $q()->where('updated_at', '<', $start)->update(['is_active' => false]);
    }

    /** @param array<int, array<string, mixed>> $buffer */
    private function flush(array $buffer): void
    {
        InstrumentMaster::upsert(
            $buffer,
            ['source', 'exchange', 'instrument_token'],
            ['symbol', 'name', 'instrument_type', 'expiry_date', 'strike_price',
                'option_type', 'lot_size', 'tick_size', 'is_active', 'updated_at'],
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function map(array $row): array
    {
        $optionType = strtoupper((string) ($row['pOptionType'] ?? ''));
        $now = CarbonImmutable::now();

        return [
            'source'           => self::SOURCE,
            'exchange'         => (string) $row['pExchSeg'],
            'instrument_token' => (string) $row['pSymbol'],
            'symbol'           => (string) ($row['pTrdSymbol'] ?? ''),
            'name'             => ($row['pSymbolName'] ?? '') !== '' ? (string) $row['pSymbolName'] : null,
            'instrument_type'  => ($row['pInstType'] ?? '') !== '' ? (string) $row['pInstType'] : null,
            'expiry_date'      => $this->expiry($row),
            'strike_price'     => $this->strike($row['dStrikePrice'] ?? null),
            'option_type'      => in_array($optionType, ['CE', 'PE'], true) ? $optionType : null,
            'lot_size'         => isset($row['lLotSize']) && (int) $row['lLotSize'] > 0 ? (int) $row['lLotSize'] : null,
            'tick_size'        => isset($row['dTickSize']) && (float) $row['dTickSize'] > 0 ? (string) (float) $row['dTickSize'] : null,
            'is_active'        => true,
            'created_at'       => $now,
            'updated_at'       => $now,
        ];
    }

    /** Dates come from the human pScripRefKey (e.g. ...30JUN26...); epoch is a fallback. */
    private function expiry(array $row): ?string
    {
        $ref = (string) ($row['pScripRefKey'] ?? '');
        if (preg_match('/(\d{2}[A-Z]{3}\d{2})/', strtoupper($ref), $m)) {
            $parsed = \DateTimeImmutable::createFromFormat('!dMy', $m[1]);
            if ($parsed !== false) {
                return $parsed->format('Y-m-d');
            }
        }

        $epoch = (int) ($row['lExpiryDate'] ?? 0);
        if ($epoch <= 0) {
            return null;
        }

        // Epoch convention differs by segment. NSE/BSE F&O use the NEST epoch
        // (seconds since 1980-01-01) — but they always carry a date in pScripRefKey,
        // so they're resolved above and rarely reach here. MCX leaves pScripRefKey
        // empty and stores a standard Unix epoch (1970) at 23:59:59 UTC on expiry day;
        // adding the NEST offset there over-shoots by 10 years. Cross-checked against
        // the symbol's DDMMMYY for the full MCX universe.
        if (str_starts_with(strtolower((string) ($row['pExchSeg'] ?? '')), 'mcx')) {
            return CarbonImmutable::createFromTimestampUTC($epoch)->toDateString();
        }

        return CarbonImmutable::createFromTimestampUTC($epoch + 315532800)
            ->setTimezone('Asia/Kolkata')->toDateString();
    }

    /** Kotak strikes are ×100 (e.g. "6.54e+06"); non-options carry "-1". */
    private function strike(mixed $value): ?string
    {
        $strike = (float) ($value ?? -1);

        return $strike > 0 ? number_format($strike / 100, 4, '.', '') : null;
    }
}
