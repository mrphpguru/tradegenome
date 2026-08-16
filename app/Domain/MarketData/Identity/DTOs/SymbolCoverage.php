<?php

namespace App\Domain\MarketData\Identity\DTOs;

use App\Domain\MarketData\Identity\Enums\CoverageStatus;
use App\Domain\MarketData\MarketServices\PriceBasis;

/**
 * One configured symbol's canonical bar coverage: what it resolves to, and whether that instrument
 * actually holds history.
 *
 * A flat record of observed facts. It states where the bars are when they are not where resolution
 * points, because that difference is the whole diagnosis — without it, an identity defect and an
 * acquisition gap look identical from the outside.
 */
final readonly class SymbolCoverage
{
    /**
     * @param  string|null  $barsFoundOn  canonical key of a sibling that DOES hold bars, when
     *                                    resolution landed somewhere empty
     */
    public function __construct(
        public string $symbol,
        /** The DECLARED analytical basis; null when the symbol is undeclared. */
        public ?PriceBasis $basis,
        public ?string $canonicalKey,
        public ?string $kind,
        public ?string $segment,
        public int $m1Rows,
        public ?string $earliest,
        public ?string $latest,
        public int $duplicates,
        public CoverageStatus $status,
        public ?string $barsFoundOn = null,
        public ?int $barsFoundOnRows = null,
        /** The instant front-month was resolved at — null for as-of-independent bases. */
        public ?string $resolvedAsOf = null,
    ) {}

    /**
     * Why this row reads the way it does.
     *
     * For a declared-index symbol with no history the note names the futures that DO hold bars —
     * so the reader can see the substitution that was deliberately not made.
     */
    private function note(): string
    {
        if ($this->barsFoundOn !== null) {
            $found = $this->barsFoundOn.' has '.number_format((int) $this->barsFoundOnRows);

            return $this->basis === PriceBasis::Index
                ? $found.' (NOT used — basis is INDEX)'
                : $found;
        }

        return $this->resolvedAsOf === null ? '' : 'as-of '.$this->resolvedAsOf;
    }

    /** @return array<string,scalar|null> for the console table */
    public function toRow(): array
    {
        return [
            'symbol' => $this->symbol,
            'basis' => $this->basis?->label() ?? '(undeclared)',
            'instrument' => $this->canonicalKey ?? '—',
            'kind' => $this->kind ?? '—',
            'segment' => $this->segment ?? '—',
            'm1_rows' => number_format($this->m1Rows),
            'earliest' => $this->earliest ?? '—',
            'latest' => $this->latest ?? '—',
            'dupes' => $this->duplicates,
            'status' => $this->status->label(),
            'note' => $this->note(),
        ];
    }
}
