<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;

/**
 * Maps raw SmartAPI scrip-master rows onto the instrument master and upserts them,
 * filtered to the segments we care about. Pure mapping + idempotent upsert (keyed by
 * source+exchange+token), so re-running refreshes in place. Takes decoded rows so it's
 * testable without the network — the command does the fetch.
 */
final class ScripMasterImporter
{
    public const SOURCE = 'smartapi';

    /** NSE + BSE + MCX, including their F&O segments. */
    public const DEFAULT_SEGMENTS = ['NSE', 'NFO', 'BSE', 'BFO', 'MCX'];

    private const CHUNK = 1000;

    /**
     * @param  iterable<int, array<string, mixed>>  $rows  raw scrip-master entries
     * @param  array<int, string>  $segments  exch_seg values to keep
     * @return int  number of instruments upserted
     */
    public function import(iterable $rows, array $segments = self::DEFAULT_SEGMENTS): int
    {
        $segments = array_flip($segments);
        $buffer = [];
        $count = 0;

        foreach ($rows as $row) {
            if (! isset($row['exch_seg'], $row['token']) || ! isset($segments[$row['exch_seg']])) {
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
        $symbol = (string) ($row['symbol'] ?? '');
        $type = ($row['instrumenttype'] ?? '') !== '' ? (string) $row['instrumenttype'] : null;
        $now = CarbonImmutable::now();

        return [
            'source'           => self::SOURCE,
            'exchange'         => (string) $row['exch_seg'],
            'instrument_token' => (string) $row['token'],
            'symbol'           => $symbol,
            'name'             => ($row['name'] ?? '') !== '' ? (string) $row['name'] : null,
            'instrument_type'  => $type,
            'expiry_date'      => $this->expiry($row['expiry'] ?? null),
            'strike_price'     => $this->strike($row['strike'] ?? null),
            'option_type'      => $this->optionType($symbol, $type),
            'lot_size'         => isset($row['lotsize']) && (int) $row['lotsize'] > 0 ? (int) $row['lotsize'] : null,
            'tick_size'        => isset($row['tick_size']) && (float) $row['tick_size'] > 0 ? (string) (float) $row['tick_size'] : null,
            'is_active'        => true,
            'created_at'       => $now,
            'updated_at'       => $now,
        ];
    }

    private function expiry(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }

        foreach (['dMY', 'd-M-Y', 'd-m-Y', 'Y-m-d'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $raw);
            if ($parsed !== false) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    /** SmartAPI strikes are ×100 (paise); equities carry "-1". */
    private function strike(mixed $value): ?string
    {
        $strike = (float) ($value ?? -1);

        return $strike > 0 ? number_format($strike / 100, 4, '.', '') : null;
    }

    private function optionType(string $symbol, ?string $instrumentType): ?string
    {
        if ($instrumentType === null || ! str_starts_with($instrumentType, 'OPT')) {
            return null;
        }

        $suffix = strtoupper(substr($symbol, -2));

        return in_array($suffix, ['CE', 'PE'], true) ? $suffix : null;
    }
}
