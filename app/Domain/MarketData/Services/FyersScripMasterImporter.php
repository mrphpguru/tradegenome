<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Models\InstrumentMaster;

/**
 * Upserts normalised Fyers symbol-master rows into instrument_master with source='fyers'.
 *
 * Keyed on (source, exchange, instrument_token) like every other provider, so re-running refreshes
 * in place rather than duplicating — the master is a mirror of the provider's universe, not an
 * append log.
 *
 * Takes already-normalised rows so the mapping lives in the source and this stays testable without
 * the network.
 */
final class FyersScripMasterImporter
{
    public const SOURCE = 'fyers';

    private const CHUNK = 1000;

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return int  instruments upserted
     */
    public function import(iterable $rows): int
    {
        $buffer = [];
        $count = 0;
        $now = now();

        foreach ($rows as $row) {
            if (($row['token'] ?? '') === '' || ($row['exchange'] ?? '') === '') {
                continue;
            }

            $buffer[] = [
                'source' => self::SOURCE,
                'exchange' => $row['exchange'],
                'instrument_token' => (string) $row['token'],
                'symbol' => mb_substr((string) $row['symbol'], 0, 64),
                'name' => mb_substr((string) ($row['name'] ?? ''), 0, 64),
                'instrument_type' => $row['instrument_type'] !== null
                    ? mb_substr((string) $row['instrument_type'], 0, 16)
                    : null,
                'expiry_date' => $row['expiry'] ?? null,
                'strike_price' => $row['strike'] ?? null,
                'option_type' => $row['option_type'] ?? null,
                'lot_size' => $row['lot_size'] ?? null,
                'tick_size' => $row['tick_size'] ?? null,
                'is_active' => true,
                'metadata_json' => json_encode($row['meta'] ?? []),
                'created_at' => $now,
                'updated_at' => $now,
            ];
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
                'option_type', 'lot_size', 'tick_size', 'is_active', 'metadata_json', 'updated_at'],
        );
    }
}
