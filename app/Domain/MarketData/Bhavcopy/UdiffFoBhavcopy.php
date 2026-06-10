<?php

namespace App\Domain\MarketData\Bhavcopy;

use Carbon\CarbonImmutable;

/**
 * SEBI UDiFF common F&O bhavcopy parser — shared by NSE and BSE (same column schema,
 * different URL). Header-driven (column order-independent). Keeps index/stock option
 * + future rows; classifies by OptnTp (CE/PE = option, else future). Underlying
 * filtering happens downstream.
 */
final class UdiffFoBhavcopy implements BhavcopySource
{
    public function __construct(
        private readonly string $segment,
        private readonly string $urlTemplate, // {Ymd} placeholder
        private readonly string $eodTime,
        private readonly bool $zipped = true, // NSE ships a .csv.zip; BSE serves the .CSV directly
    ) {}

    public function segment(): string
    {
        return $this->segment;
    }

    public function eodTime(): string
    {
        return $this->eodTime;
    }

    public function url(CarbonImmutable $date): string
    {
        return str_replace('{Ymd}', $date->format('Ymd'), $this->urlTemplate);
    }

    public function isZipped(): bool
    {
        return $this->zipped;
    }

    public function parse(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv));
        if ($lines === false || count($lines) < 2) {
            return [];
        }

        $headers = str_getcsv((string) array_shift($lines));
        $idx = array_flip($headers);

        // Required columns; bail if the schema isn't UDiFF.
        foreach (['TckrSymb', 'XpryDt', 'StrkPric', 'OptnTp', 'ClsPric', 'OpnIntrst'] as $col) {
            if (! isset($idx[$col])) {
                return [];
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $c = str_getcsv($line);
            $optnTp = strtoupper(trim((string) ($c[$idx['OptnTp']] ?? '')));
            $isOption = in_array($optnTp, ['CE', 'PE'], true);

            $expiry = $this->date((string) ($c[$idx['XpryDt']] ?? ''));
            if ($expiry === null) {
                continue;
            }

            $rows[] = new BhavcopyRow(
                underlying: strtoupper(trim((string) ($c[$idx['TckrSymb']] ?? ''))),
                kind: $isOption ? 'option' : 'future',
                expiry: $expiry,
                strike: $isOption ? (float) ($c[$idx['StrkPric']] ?? 0) : null,
                optionType: $isOption ? $optnTp : null,
                close: is_numeric($c[$idx['ClsPric']] ?? null) ? (float) $c[$idx['ClsPric']] : null,
                oi: (int) ($c[$idx['OpnIntrst']] ?? 0),
                volume: isset($idx['TtlTradgVol']) ? (int) ($c[$idx['TtlTradgVol']] ?? 0) : 0,
            );
        }

        return $rows;
    }

    /** UDiFF dates are ISO (YYYY-MM-DD), sometimes with a time component. */
    private function date(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($raw)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
