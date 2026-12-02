<?php

namespace App\Domain\MarketData\Bhavcopy;

use Carbon\CarbonImmutable;

/**
 * NSE's pre-UDiFF F&O bhavcopy (fo{DD}{MON}{YYYY}bhav.csv.zip), the only format NSE publishes for days before
 * Jan 2024 (UDiFF exists from Jan 2024; this one ended 5 Jul 2024). Same normalized rows as UdiffFoBhavcopy:
 * CONTRACTS = number of contracts (UDiFF TtlTradgVol), OPEN_INT = units (UDiFF OpnIntrst); both checked against
 * the turnover and lot size on 2 Dec 2026. Used as the fallback of the 'nse' source (config marketdata.backfill).
 */
final class NseLegacyFoBhavcopy implements BhavcopySource
{
    private const MONTHS = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

    public function __construct(
        private readonly string $urlTemplate, // {Y} {MON} {d} placeholders, e.g. .../{Y}/{MON}/fo{d}{MON}{Y}bhav.csv.zip
        private readonly string $eodTime,
        private readonly string $segment = 'nse_fo',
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
        return strtr($this->urlTemplate, [
            '{Y}' => $date->format('Y'),
            '{MON}' => self::MONTHS[$date->month - 1],
            '{d}' => $date->format('d'),
        ]);
    }

    public function isZipped(): bool
    {
        return true;
    }

    public function parse(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv));
        if ($lines === false || count($lines) < 2) {
            return [];
        }

        $idx = array_flip(array_map('trim', str_getcsv((string) array_shift($lines))));
        foreach (['INSTRUMENT', 'SYMBOL', 'EXPIRY_DT', 'STRIKE_PR', 'OPTION_TYP', 'CLOSE', 'OPEN_INT', 'CONTRACTS'] as $col) {
            if (! isset($idx[$col])) {
                return [];
            }
        }

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $c = str_getcsv($line);
            $instrument = strtoupper(trim((string) ($c[$idx['INSTRUMENT']] ?? '')));
            if (! in_array($instrument, ['OPTIDX', 'OPTSTK', 'FUTIDX', 'FUTSTK'], true)) {
                continue;
            }
            $isOption = str_starts_with($instrument, 'OPT');
            $expiry = $this->date((string) ($c[$idx['EXPIRY_DT']] ?? ''));
            if ($expiry === null) {
                continue;
            }
            $type = strtoupper(trim((string) ($c[$idx['OPTION_TYP']] ?? '')));
            if ($isOption && ! in_array($type, ['CE', 'PE'], true)) {
                continue;
            }
            $close = trim((string) ($c[$idx['CLOSE']] ?? ''));

            $rows[] = new BhavcopyRow(
                underlying: strtoupper(trim((string) ($c[$idx['SYMBOL']] ?? ''))),
                kind: $isOption ? 'option' : 'future',
                expiry: $expiry,
                strike: $isOption ? (float) ($c[$idx['STRIKE_PR']] ?? 0) : null,
                optionType: $isOption ? $type : null,
                close: is_numeric($close) ? (float) $close : null,
                oi: (int) (float) ($c[$idx['OPEN_INT']] ?? 0),
                volume: (int) (float) ($c[$idx['CONTRACTS']] ?? 0),
            );
        }

        return $rows;
    }

    /** Legacy expiry dates are DD-Mon-YYYY (e.g. 28-Oct-2021). */
    private function date(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        $d = CarbonImmutable::createFromFormat('!d-M-Y', ucfirst(strtolower($raw)), 'UTC');

        return $d === false ? null : $d->toDateString();
    }
}
