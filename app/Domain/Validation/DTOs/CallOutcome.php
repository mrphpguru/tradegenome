<?php

namespace App\Domain\Validation\DTOs;

use App\Domain\Validation\Enums\Outcome;
use App\Domain\Validation\Enums\Regime;
use App\Domain\Validation\ValueObjects\CallSpec;

/**
 * The scored result of an influencer call (Validation context, Mode B): the call, its
 * realized forward move (price at the call, close return, favorable/adverse excursions),
 * the scored Outcome, and the regime it fired in. A pure carrier; the CallScorer fills it.
 */
final readonly class CallOutcome
{
    public function __construct(
        public CallSpec $call,
        public Outcome $outcome,
        public Regime $regime,
        public ?float $priceAt = null,
        public ?float $retClose = null,
        public ?float $mfe = null,
        public ?float $mae = null,
        public ?int $holdingBars = null,
    ) {}
}
