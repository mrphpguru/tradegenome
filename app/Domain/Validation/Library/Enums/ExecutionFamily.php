<?php

namespace App\Domain\Validation\Library\Enums;

/**
 * The execution family a library strategy belongs to (docs/strategy-lab/strategy-factory/
 * 02_EXECUTION_CAPABILITY_MODEL.md). The single discriminator that decides which CapabilityProvider
 * and Cloner handle a strategy. Registering an id here does NOT make it runnable — that requires a
 * registered provider (and, to clone, a cloner). A family with no provider resolves to Encyclopedia.
 */
enum ExecutionFamily: string
{
    case SystematicSingle = 'systematic_single';   // single-bar boolean setups (flat ruleset) — live
    case SequentialProcess = 'sequential_process'; // ordered setups w/ anchors + glossary — live
    case StructureSmc = 'structure_smc';           // Smart-Money Concepts — no provider yet
    case OptionsMultileg = 'options_multileg';     // multi-leg options — no provider yet
    case FuturesSpread = 'futures_spread';         // calendar / inter-commodity spreads — no provider yet
    case EventDriven = 'event_driven';             // earnings / expiry / macro events — no provider yet

    public function label(): string
    {
        return match ($this) {
            self::SystematicSingle => 'Systematic',
            self::SequentialProcess => 'Sequential',
            self::StructureSmc => 'Smart Money Concepts',
            self::OptionsMultileg => 'Options',
            self::FuturesSpread => 'Futures Spread',
            self::EventDriven => 'Event-Driven',
        };
    }
}
