<?php

namespace App\Domain\BrokerImport\DTOs;

/**
 * Output of KotakNeoContractNoteParser: the individual fills from the
 * detailed trade table, plus the broker's per-contract summary lines
 * (for cross-checking the aggregation).
 */
final readonly class ParsedContractNote
{
    /**
     * @param  list<ContractNoteFill>     $fills
     * @param  list<ContractSummaryLine>  $summary
     */
    public function __construct(
        public array $fills,
        public array $summary,
    ) {
    }
}
