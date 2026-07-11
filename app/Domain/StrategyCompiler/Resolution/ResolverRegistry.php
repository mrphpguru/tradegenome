<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

use InvalidArgumentException;
use RuntimeException;

/**
 * ResolverRegistry is the ordered, pluggable catalog of resolvers that the
 * resolution pipeline composes. Registration order is significant (it defines
 * the deterministic resolution order); resolver names must be unique; the
 * registry can be frozen so the resolver set is immutable during resolution.
 */
final class ResolverRegistry
{
    /** @var array<int, Resolver> in registration order */
    private array $resolvers = [];

    /** @var array<string, true> registered resolver names */
    private array $names = [];

    private bool $frozen = false;

    /**
     * @throws RuntimeException When the registry is frozen.
     * @throws InvalidArgumentException When a resolver with the same name is already registered.
     */
    public function register(Resolver $resolver): void
    {
        if ($this->frozen) {
            throw new RuntimeException('Cannot register a resolver: the ResolverRegistry is frozen.');
        }

        $name = $resolver->name();
        if (isset($this->names[$name])) {
            throw new InvalidArgumentException(sprintf('A resolver named "%s" is already registered.', $name));
        }

        $this->names[$name] = true;
        $this->resolvers[] = $resolver;
    }

    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    public function has(string $name): bool
    {
        return isset($this->names[$name]);
    }

    public function count(): int
    {
        return count($this->resolvers);
    }

    /**
     * Resolvers in registration (resolution) order.
     *
     * @return array<int, Resolver>
     */
    public function resolvers(): array
    {
        return $this->resolvers;
    }
}
