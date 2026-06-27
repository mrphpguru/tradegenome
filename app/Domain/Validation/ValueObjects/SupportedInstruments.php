<?php

namespace App\Domain\Validation\ValueObjects;

/**
 * The instruments Validation v1 is allowed to operate on (Validation context) — restricted
 * to the Dataset-covered set, so a run can never be requested for an instrument without
 * candle data. Decision recorded in docs/strategy-lab/VALIDATION_CONTEXT_DESIGN.md (owner, 2026-06-13).
 */
final class SupportedInstruments
{
    public const INSTRUMENTS = [
        'NIFTY', 'BANKNIFTY', 'FINNIFTY', 'SENSEX', 'CRUDEOIL', 'NATURALGAS',
    ];

    /** @return string[] */
    public static function all(): array
    {
        return self::INSTRUMENTS;
    }

    public static function supports(string $instrument): bool
    {
        return in_array(strtoupper($instrument), self::INSTRUMENTS, true);
    }
}
