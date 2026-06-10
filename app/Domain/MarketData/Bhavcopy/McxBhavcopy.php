<?php

namespace App\Domain\MarketData\Bhavcopy;

use Carbon\CarbonImmutable;

/**
 * MCX EOD bhavcopy parser (separate schema from UDiFF). Header-driven with tolerant
 * column aliases since MCX's layout has drifted across formats. Futures carry a blank
 * or 'XX' option type. NOTE: the MCX download endpoint is an AJAX call, not a static
 * file — `url()` is a best-effort template that must be verified live (see config).
 */
final class McxBhavcopy implements BhavcopySource
{
    /** Accepted header aliases → canonical field. */
    private const ALIASES = [
        'underlying'  => ['Symbol', 'CommodityName', 'Commodity', 'SYMBOL'],
        'instrument'  => ['InstrumentName', 'InstrumentType', 'INSTRUMENT'],
        'expiry'      => ['ExpiryDate', 'Expiry', 'EXPIRY_DT'],
        'strike'      => ['StrikePrice', 'Strike', 'STRIKE_PR'],
        'optionType'  => ['OptionType', 'OptType', 'OPTION_TYP'],
        'close'       => ['ClosePrice', 'Close', 'CLOSE'],
        'oi'          => ['OpenInterest', 'OI', 'OPEN_INT'],
        'volume'      => ['Volume', 'Vol', 'VOLUME'],
    ];

    public function __construct(
        private readonly string $urlTemplate,
        private readonly string $eodTime,
    ) {}

    public function segment(): string
    {
        return 'mcx_fo';
    }

    public function eodTime(): string
    {
        return $this->eodTime;
    }

    public function url(CarbonImmutable $date): string
    {
        return str_replace(['{Ymd}', '{d-M-Y}'], [$date->format('Ymd'), $date->format('d-M-Y')], $this->urlTemplate);
    }

    public function isZipped(): bool
    {
        return false;
    }

    public function parse(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv));
        if ($lines === false || count($lines) < 2) {
            return [];
        }

        $map = $this->resolveColumns(str_getcsv((string) array_shift($lines)));
        if ($map === null) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $c = str_getcsv($line);
            $val = fn (string $f) => isset($map[$f]) ? trim((string) ($c[$map[$f]] ?? '')) : '';

            $expiry = $this->date($val('expiry'));
            if ($expiry === null) {
                continue;
            }

            $optType = strtoupper($val('optionType'));
            $isOption = in_array($optType, ['CE', 'PE'], true);

            $rows[] = new BhavcopyRow(
                underlying: strtoupper($val('underlying')),
                kind: $isOption ? 'option' : 'future',
                expiry: $expiry,
                strike: $isOption ? (float) $val('strike') : null,
                optionType: $isOption ? $optType : null,
                close: is_numeric($val('close')) ? (float) $val('close') : null,
                oi: (int) $val('oi'),
                volume: (int) $val('volume'),
            );
        }

        return $rows;
    }

    /**
     * @param  array<int, string>  $headers
     * @return array<string, int>|null  canonical field => column index
     */
    private function resolveColumns(array $headers): ?array
    {
        $trimmed = array_map('trim', $headers);
        $map = [];
        foreach (self::ALIASES as $field => $aliases) {
            foreach ($aliases as $alias) {
                $i = array_search($alias, $trimmed, true);
                if ($i !== false) {
                    $map[$field] = $i;
                    break;
                }
            }
        }

        // Need at least underlying + expiry + oi to be a usable MCX bhavcopy.
        return isset($map['underlying'], $map['expiry'], $map['oi']) ? $map : null;
    }

    private function date(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        foreach (['d-M-Y', 'dMy', 'dMY', 'Y-m-d', 'd/m/Y'] as $fmt) {
            $d = \DateTimeImmutable::createFromFormat('!'.$fmt, strtoupper($raw));
            if ($d !== false) {
                return $d->format('Y-m-d');
            }
        }
        try {
            return CarbonImmutable::parse($raw)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
