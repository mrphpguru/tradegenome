<?php

namespace App\Domain\Validation\Library\DTOs;

use App\Domain\Validation\Library\Enums\LibraryTier;
use App\Domain\Validation\Library\Models\ReferenceBacktest;

/**
 * A resolved catalog entry as the Library surface renders it: the house strategy's identity + its
 * authored profile + its COMPUTED tier (docs/strategy-lab/strategy-factory/12 §3). `cloneable`
 * derives from the tier + a supporting cloner (P2). `reference` is the computed backtest evidence
 * (P4) — present only for Deployable entries that have been run; `verified` = it cleared the gate.
 */
final readonly class LibraryEntry
{
    public function __construct(
        public int $id,
        public string $name,
        public LibraryProfile $profile,
        public LibraryTier $tier,
        public bool $cloneable,
        public ?ReferenceBacktest $reference = null,
        public bool $verified = false,
    ) {}
}
