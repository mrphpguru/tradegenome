<?php

namespace App\Domain\MarketData\Bhavcopy;

use Carbon\CarbonImmutable;

/**
 * An exchange's EOD bhavcopy: how to locate the file for a date, whether it's zipped,
 * the segment label + EOD time to stamp captures with, and how to parse its CSV into
 * normalized BhavcopyRow[]. NSE/BSE share the UDiFF parser; MCX has its own.
 */
interface BhavcopySource
{
    public function segment(): string;   // nse_fo | bse_fo | mcx_fo

    public function eodTime(): string;   // 'HH:MM' IST stamped on the EOD capture

    public function url(CarbonImmutable $date): string;

    public function isZipped(): bool;

    /**
     * @return array<int, BhavcopyRow>
     */
    public function parse(string $csv): array;
}
