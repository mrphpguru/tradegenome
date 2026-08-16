<?php

namespace App\Domain\MarketData\Provider\Routing;

use App\Domain\Dataset\DTOs\Bar;

/**
 * The outcome of one routing decision, including the road not taken.
 *
 * Carries every attempt rather than just the winner, because "who served this" and "who was
 * supposed to serve it" are different questions and only the pair of them explains a fallback.
 */
final readonly class RoutingResult
{
    /**
     * @param  list<Bar>  $bars
     * @param  list<RoutingAttempt>  $attempts  in the order they were considered
     */
    public function __construct(
        public array $bars,
        public ?string $usedProvider,
        public ?string $requestedProvider,
        public array $attempts,
    ) {}

    public function succeeded(): bool
    {
        return $this->usedProvider !== null;
    }

    /** True when the provider that served is not the one precedence intended. */
    public function fellBack(): bool
    {
        return $this->succeeded()
            && $this->requestedProvider !== null
            && $this->usedProvider !== $this->requestedProvider;
    }

    /** Why the intended provider did not serve — null when there was no fallback. */
    public function fallbackReason(): ?string
    {
        if (! $this->fellBack()) {
            return null;
        }

        foreach ($this->attempts as $attempt) {
            if ($attempt->provider === $this->requestedProvider) {
                return $attempt->outcome->value.($attempt->detail !== null ? ': '.$attempt->detail : '');
            }
        }

        return null;
    }

    /** @return array<string, mixed> flat shape for logging */
    public function toLogContext(): array
    {
        return [
            'requested_provider' => $this->requestedProvider,
            'used_provider' => $this->usedProvider,
            'fell_back' => $this->fellBack(),
            'fallback_reason' => $this->fallbackReason(),
            'bars' => count($this->bars),
            'attempts' => array_map(fn (RoutingAttempt $a) => $a->toArray(), $this->attempts),
        ];
    }
}
