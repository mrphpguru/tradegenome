<?php

namespace App\Domain\Validation\Enums;

/**
 * Why the trader is creating a strategy (Strategy Thesis, Step 0). Sets the lens the evidence
 * is read through — validating a stranger's claim earns more skepticism than improving an edge
 * I already run. "Replace losing" is flagged as emotionally loaded (revenge / sunk cost).
 */
enum ThesisIntent: string
{
    case ValidateClaim = 'validate_claim';
    case OwnIdea = 'own_idea';
    case ImproveExisting = 'improve_existing';
    case ReplaceLosing = 'replace_losing';
    case OiBased = 'oi_based';
    case NatGas = 'natgas';
    case Nifty = 'nifty';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ValidateClaim => 'Validate a claim',
            self::OwnIdea => 'My own idea',
            self::ImproveExisting => 'Improve an existing strategy',
            self::ReplaceLosing => 'Replace a losing strategy',
            self::OiBased => 'OI / option-chain setup',
            self::NatGas => 'Natural Gas setup',
            self::Nifty => 'NIFTY setup',
            self::Other => 'Other',
        };
    }

    /** Intents that carry emotional risk and deserve a higher evidence bar. */
    public function isEmotionallyLoaded(): bool
    {
        return $this === self::ReplaceLosing;
    }
}
