<?php

namespace App\Domain\MarketData\Provider\Routing;

/** One provider's turn in a routing decision — what it was asked, and what came back. */
final readonly class RoutingAttempt
{
    public function __construct(
        public string $provider,
        public RoutingOutcome $outcome,
        public ?string $detail = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'provider' => $this->provider,
            'outcome' => $this->outcome->value,
            'detail' => $this->detail,
        ], fn ($v) => $v !== null);
    }
}
