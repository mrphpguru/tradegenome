<?php

namespace App\Domain\MarketData\Provider\Limits;

/**
 * The one place that answers "what may we ask of this source, and how often?".
 *
 * Reads declared configuration and hands back a {@see ProviderLimits} for any provider key —
 * including one it has never heard of, which answers UNKNOWN on every dimension rather than
 * throwing. An unregistered source is therefore safe by default: nothing can conclude it has
 * capacity to spare.
 *
 * Deliberately knows no provider names in code. Adding a source is a config block.
 */
final class ProviderLimitRegistry
{
    /** @var array<string, ProviderLimits> */
    private array $cache = [];

    /** @param array<string, mixed> $config the `provider_limits.providers` block */
    public function __construct(private readonly array $config) {}

    public function for(string $provider): ProviderLimits
    {
        return $this->cache[$provider] ??= $this->build($provider);
    }

    /** @return list<string> providers that have declared anything at all */
    public function declared(): array
    {
        return array_keys($this->config);
    }

    private function build(string $provider): ProviderLimits
    {
        $spec = $this->config[$provider] ?? null;

        if (! is_array($spec)) {
            // Never invent capacity for a source nobody has described.
            return new ProviderLimits($provider, 'unknown', [], [], ['no limits declared for this provider']);
        }

        return new ProviderLimits(
            provider: $provider,
            type: (string) ($spec['type'] ?? 'unknown'),
            limits: $this->hydrate($spec['limits'] ?? []),
            capabilityLimits: array_map(
                fn ($overrides) => $this->hydrate(is_array($overrides) ? $overrides : []),
                (array) ($spec['capabilities'] ?? []),
            ),
            demerits: array_values((array) ($spec['demerits'] ?? [])),
            retryOnSignals: array_values((array) ($spec['retry_on_signals'] ?? [])),
        );
    }

    /**
     * Config declares `[value, source, note]`; anything malformed becomes UNKNOWN rather than a
     * silently coerced number.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, LimitValue>
     */
    private function hydrate(array $raw): array
    {
        $out = [];
        foreach ($raw as $dimension => $spec) {
            if (LimitDimension::tryFrom((string) $dimension) === null) {
                continue;   // unknown dimension names are ignored, not guessed at
            }

            $source = LimitSource::tryFrom((string) ($spec['source'] ?? '')) ?? LimitSource::Unknown;
            $value = $spec['value'] ?? null;
            $note = isset($spec['note']) ? (string) $spec['note'] : null;

            $out[(string) $dimension] = ($source === LimitSource::Unknown || ! is_numeric($value))
                ? LimitValue::unknown($note)
                : new_limit_value((float) $value, $source, $note);
        }

        return $out;
    }
}

/**
 * Builds a LimitValue for a runtime-selected source. The named constructors on LimitValue exist for
 * readable hand-written declarations; this covers the config path where the source is data.
 *
 * @internal
 */
function new_limit_value(float $value, LimitSource $source, ?string $note): LimitValue
{
    return match ($source) {
        LimitSource::VendorDocumented => LimitValue::vendorDocumented($value, $note),
        LimitSource::InternalDocumented => LimitValue::internalDocumented($value, $note),
        LimitSource::Observed => LimitValue::observed($value, $note),
        LimitSource::Assumed => LimitValue::assumed($value, $note),
        LimitSource::Unknown => LimitValue::unknown($note),
    };
}
