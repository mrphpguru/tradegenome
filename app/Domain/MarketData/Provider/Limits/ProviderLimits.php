<?php

namespace App\Domain\MarketData\Provider\Limits;

/**
 * One source's declared operating envelope: what it will tolerate, what it meters, how it wants to
 * be retried, and what it is known to be bad at.
 *
 * Capability overrides exist because providers do not constrain every endpoint alike — a vendor may
 * allow generous quote polling and meter history tightly. A capability that declares nothing
 * inherits the provider default, so the common case stays a single declaration.
 *
 * This object is DECLARED policy only. What actually happened at runtime — 403s, latency, quota
 * burnt — is observed telemetry and belongs elsewhere; conflating the two is how a provider's
 * stated limit silently becomes whatever it last did.
 */
final readonly class ProviderLimits
{
    /**
     * @param  array<string, LimitValue>  $limits            dimension value => limit
     * @param  array<string, array<string, LimitValue>>  $capabilityLimits  fact_type => overrides
     * @param  list<string>  $demerits                       human-readable operating limitations
     * @param  list<string>  $retryOnSignals                 response markers that mean "back off"
     */
    public function __construct(
        public string $provider,
        public string $type,
        public array $limits = [],
        public array $capabilityLimits = [],
        public array $demerits = [],
        public array $retryOnSignals = [],
    ) {}

    /**
     * The limit for a dimension, narrowed to a capability when that capability declares its own.
     *
     * Never returns null: an undeclared dimension answers UNKNOWN, so a caller cannot mistake
     * silence for permission.
     */
    public function limit(LimitDimension $dimension, ?string $capability = null): LimitValue
    {
        if ($capability !== null && isset($this->capabilityLimits[$capability][$dimension->value])) {
            return $this->capabilityLimits[$capability][$dimension->value];
        }

        return $this->limits[$dimension->value] ?? LimitValue::unknown('not declared');
    }

    /** Dimensions this provider has actually established, for gap reporting. */
    public function knownDimensions(): array
    {
        return array_values(array_filter(
            array_keys($this->limits),
            fn (string $d) => $this->limits[$d]->isKnown()
        ));
    }

    /** Declared dimensions whose figure is still unestablished — the honest to-do list. */
    public function unknownDimensions(): array
    {
        return array_values(array_filter(
            array_keys($this->limits),
            fn (string $d) => ! $this->limits[$d]->isKnown()
        ));
    }
}
