<?php

namespace App\Domain\BrokerImport\Parsers;

use App\Domain\BrokerImport\DTOs\ContractNoteFill;
use App\Domain\BrokerImport\DTOs\ContractSummaryLine;
use App\Domain\BrokerImport\DTOs\ParsedContractNote;
use App\Domain\BrokerImport\Exceptions\ContractNoteParseException;
use App\Domain\Execution\Enums\LegSide;
use Carbon\CarbonImmutable;

/**
 * Parses the plain text extracted from a Kotak Neo contract-note PDF
 * **via `pdftotext -raw`** into individual fills.
 *
 * `-raw` keeps the PDF's content-stream order, which lays each fill out
 * as a regular block — unlike `-layout`, which scrambles the dense
 * multi-fill sections. Calibrated against real notes (NSE F&O + MCX
 * commodity); see docs/IMP-2 §5.
 *
 * Two regions:
 *  - "Derivative Segment Summary" (one line per contract) → the broker's
 *    per-contract buy/sell weighted averages, kept for cross-checking.
 *  - the detailed trade table (after the first `Cl. Corp.` line) → fills.
 *
 * Each detailed fill is a block:
 *
 *     NSEF 1300000151966395 13:24:232078905 13:24:23   ← exch, order no, order-time+trade-no, trade-time
 *     OPTIDX NIFTY 26/MAY/26 23600                     ← contract description (wraps)
 *     CE
 *     B 65 175.4500 0.1538 175.6038 11,414.25          ← side, qty, gross price, brokerage, net, total
 *
 * Brought-forward (B/F) positions have no exchange/order header and are
 * skipped (they are not trades executed in this note). The trade-table
 * header can't be located → ContractNoteParseException::tableNotFound.
 */
final class KotakNeoContractNoteParser
{
    /** exch, order no, (order-time + trade-no glued), trade-time */
    private const FILL_HEADER = '/^(\S+)\s+(\d+)\s+(\d{2}:\d{2}:\d{2})(\d+)\s+(\d{2}:\d{2}:\d{2})$/';

    /** side, qty, gross price (first decimal after qty) */
    private const FILL_DATA = '/^(B|S)\s+(\d+)\s+([0-9][0-9,]*\.\d+)/';

    private const BOUNDARIES = [
        'Buy Average', 'Sell Average', 'Net Average', 'Cl. Corp.', 'B/F',
        'Debit Total', 'Credit Total', 'Due to us', 'Page:', 'Exch',
    ];

    public function parse(string $extractedText): ParsedContractNote
    {
        $lines = $this->lines($extractedText);

        $detailStart = $this->firstIndexOf($lines, 'Cl. Corp.');
        if ($detailStart === null) {
            throw ContractNoteParseException::tableNotFound();
        }

        $summaryStart = $this->firstIndexOf($lines, 'Derivative Segment Summary') ?? 0;
        $detailEnd = $this->firstIndexOf($lines, 'Net Payin and Payout Summary') ?? count($lines);

        $summary = $this->parseSummary(array_slice($lines, $summaryStart, $detailStart - $summaryStart));
        $fills = $this->parseDetail(
            array_slice($lines, $detailStart, $detailEnd - $detailStart),
            $this->findTradeDate($lines),
        );

        return new ParsedContractNote($fills, $summary);
    }

    /**
     * @param  array<int, string>  $lines
     * @return list<ContractSummaryLine>
     */
    private function parseSummary(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            if (! preg_match('/^OPT(IDX|FUT|STK)\s/', $line)) {
                continue;
            }

            $tokens = preg_split('/\s+/', $line);
            if ($tokens === false || count($tokens) < 7) {
                continue;
            }

            $type = $tokens[4];
            $exchange = 'NSE';
            if (str_contains($type, '-')) {
                [$type, $exch] = explode('-', $type, 2);
                $exchange = strtoupper($exch);
            } elseif ($tokens[0] === 'OPTFUT') {
                $exchange = 'MCX';
            }

            $instrument = implode(' ', [$tokens[0], $tokens[1], $tokens[2], $tokens[3], $type]);
            $code = strtoupper(rtrim($tokens[5], '/'));
            $broughtForward = in_array($code, ['BF', 'CF'], true);

            $out[] = new ContractSummaryLine(
                instrument: $instrument,
                exchange: $exchange,
                side: $broughtForward ? null : ($code === 'B' ? LegSide::Buy : LegSide::Sell),
                quantity: (int) abs((int) str_replace(',', '', $tokens[6])),
                wap: $broughtForward ? null : ($tokens[7] ?? null),
                broughtForward: $broughtForward,
            );
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $lines
     * @return list<ContractNoteFill>
     */
    private function parseDetail(array $lines, ?CarbonImmutable $tradeDate): array
    {
        $fills = [];
        $header = null;
        $contractParts = [];

        foreach ($lines as $line) {
            if (preg_match(self::FILL_HEADER, $line, $m)) {
                $header = [
                    'exchange'  => $this->mapExchange($m[1]),
                    'orderNo'   => $m[2],
                    'tradeNo'   => $m[4],
                    'tradeTime' => $m[5],
                ];
                $contractParts = [];

                continue;
            }

            if (preg_match(self::FILL_DATA, $line, $m)) {
                if ($header !== null && $contractParts !== []) {
                    $fills[] = new ContractNoteFill(
                        instrument: implode(' ', $contractParts),
                        exchange: $header['exchange'],
                        side: $m[1] === 'B' ? LegSide::Buy : LegSide::Sell,
                        quantity: (int) $m[2],
                        price: str_replace(',', '', $m[3]),
                        tradeTime: $this->combineTime($tradeDate, $header['tradeTime']),
                        orderNo: $header['orderNo'],
                        tradeNo: $header['tradeNo'],
                    );
                }
                $header = null;
                $contractParts = [];

                continue;
            }

            if ($this->isBoundary($line)) {
                $header = null;
                $contractParts = [];

                continue;
            }

            // A contract-description fragment — only meaningful inside a fill block.
            if ($header !== null) {
                $contractParts[] = $line;
            }
        }

        return $fills;
    }

    private function combineTime(?CarbonImmutable $tradeDate, string $time): ?CarbonImmutable
    {
        if ($tradeDate === null) {
            return null;
        }

        [$h, $m, $s] = array_map('intval', explode(':', $time));

        return $tradeDate->setTime($h, $m, $s);
    }

    private function mapExchange(string $exch): string
    {
        $u = strtoupper($exch);

        return match (true) {
            str_starts_with($u, 'MCX')                          => 'MCX',
            str_starts_with($u, 'NSE')                          => 'NSE',
            str_starts_with($u, 'BSE')                          => 'BSE',
            str_starts_with($u, 'NCX'), str_starts_with($u, 'NCD') => 'NCDEX',
            default                                             => $u,
        };
    }

    private function isBoundary(string $line): bool
    {
        foreach (self::BOUNDARIES as $marker) {
            if (str_starts_with($line, $marker)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function findTradeDate(array $lines): ?CarbonImmutable
    {
        foreach ($lines as $line) {
            if (preg_match('#Trade Date\s+(\d{1,2})/(\d{1,2})/(\d{4})#', $line, $m)) {
                return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1], 0, 0, 0, 'Asia/Kolkata');
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function lines(string $text): array
    {
        $split = preg_split('/\r\n|\r|\n/', $text) ?: [];

        return array_values(array_filter(
            array_map('trim', $split),
            static fn (string $l) => $l !== '',
        ));
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function firstIndexOf(array $lines, string $needle): ?int
    {
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, $needle)) {
                return $i;
            }
        }

        return null;
    }
}
