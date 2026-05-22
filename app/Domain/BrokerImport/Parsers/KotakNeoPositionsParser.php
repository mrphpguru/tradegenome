<?php

namespace App\Domain\BrokerImport\Parsers;

use App\Domain\BrokerImport\DTOs\NormalizedRow;
use App\Domain\BrokerImport\Symbols\NseOptionSymbolParser;
use Carbon\CarbonImmutable;
use RuntimeException;

final class KotakNeoPositionsParser
{
    public const HEADER_SIGNATURE = [
        'Name', 'Product Type', 'Avg. Price', 'Net Shares', 'Profit/Loss',
        'Buy Qty', 'Buy Avg. Price', 'Buy Amount',
        'Sell Qty', 'Sell Avg. Price', 'Sell Amount',
        'Status', 'Carry Forward Quantity',
    ];

    public function __construct(
        private readonly NseOptionSymbolParser $symbolParser,
    ) {}

    public function recognizes(string $csvContent): bool
    {
        $lines = preg_split('/\r\n|\r|\n/', ltrim($csvContent));
        if ($lines === false || $lines === []) {
            return false;
        }
        return str_getcsv($lines[0]) === self::HEADER_SIGNATURE;
    }

    /**
     * @return array<int, NormalizedRow>
     */
    public function parse(string $csvContent, CarbonImmutable $referenceDate): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csvContent));
        if ($lines === false || count($lines) < 2) {
            return [];
        }

        $headers = str_getcsv($lines[0]);
        if ($headers !== self::HEADER_SIGNATURE) {
            throw new RuntimeException('CSV header does not match Kotak Neo Positions signature.');
        }

        $rows = [];
        foreach (array_slice($lines, 1) as $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line);
            if (count($cells) !== count($headers)) {
                continue;
            }

            $assoc = array_combine($headers, $cells);
            $row = $this->mapRow($assoc, $referenceDate);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, string> $cells
     */
    private function mapRow(array $cells, CarbonImmutable $referenceDate): ?NormalizedRow
    {
        if (trim($cells['Name']) === 'Total') {
            return null;
        }

        if ((int) $cells['Carry Forward Quantity'] > 0) {
            return null;
        }

        if (trim($cells['Status']) !== 'CLOSE') {
            return null;
        }

        $symbolRaw = trim($cells['Name']);
        $parsed = $this->symbolParser->parse($symbolRaw, $referenceDate);

        $shared = [
            'symbolRaw'    => $symbolRaw,
            'product'      => trim($cells['Product Type']),
            'buyQty'       => (int) $cells['Buy Qty'],
            'buyAvgPrice'  => $this->normalizeDecimal($cells['Buy Avg. Price']),
            'sellQty'      => (int) $cells['Sell Qty'],
            'sellAvgPrice' => $this->normalizeDecimal($cells['Sell Avg. Price']),
            'realizedPnl'  => $this->normalizeDecimal($cells['Profit/Loss']),
            'status'       => trim($cells['Status']),
        ];

        if ($parsed === null) {
            return new NormalizedRow(
                ...$shared,
                underlying: null,
                strike: null,
                optType: null,
                expiry: null,
                exchange: null,
                unparseable: true,
                unparseableReason: 'Symbol does not match expected NSE option shape',
            );
        }

        return new NormalizedRow(
            ...$shared,
            underlying: $parsed->underlying,
            strike: $parsed->strike,
            optType: $parsed->optType,
            expiry: $parsed->expiry,
            exchange: $parsed->exchange,
            unparseable: false,
        );
    }

    private function normalizeDecimal(string $value): string
    {
        $trimmed = trim($value);
        return $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
    }
}
