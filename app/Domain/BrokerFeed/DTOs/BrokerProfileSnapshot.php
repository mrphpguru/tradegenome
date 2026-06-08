<?php

namespace App\Domain\BrokerFeed\DTOs;

final readonly class BrokerProfileSnapshot
{
    /**
     * @param array<int, string> $exchanges
     * @param array<int, string> $products
     */
    public function __construct(
        public string $name,
        public array $exchanges,
        public array $products,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            name: (string) ($data['name'] ?? ''),
            exchanges: array_values((array) ($data['exchanges'] ?? [])),
            products: array_values((array) ($data['products'] ?? [])),
        );
    }
}
