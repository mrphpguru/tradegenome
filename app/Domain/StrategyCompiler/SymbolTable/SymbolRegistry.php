<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\SymbolTable;

use InvalidArgumentException;

/**
 * SymbolRegistry is the flat, authoritative store of symbols for a single scope.
 *
 * Registration is deterministic and rejects duplicates (same category+name in
 * the scope). Lookups are immutable — they never create or mutate anything.
 * The scoped structure ({@see SymbolTable}) composes one registry per scope.
 */
final class SymbolRegistry
{
    /** @var array<string, Symbol> localKey => symbol */
    private array $byKey = [];

    /** @var array<string, Symbol> symbolId => symbol */
    private array $byId = [];

    public function __construct(
        private readonly string $scopeId,
        private readonly SymbolKeyGenerator $keys = new SymbolKeyGenerator,
    ) {}

    public function scopeId(): string
    {
        return $this->scopeId;
    }

    /**
     * Register a new symbol in this scope.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException When category or name is empty.
     * @throws DuplicateSymbolException When (category, name) already exists here.
     */
    public function register(string $category, string $name, array $attributes = []): Symbol
    {
        if ($category === '' || $name === '') {
            throw new InvalidArgumentException('Symbol category and name must be non-empty.');
        }

        $key = $this->keys->localKey($category, $name);
        if (isset($this->byKey[$key])) {
            throw DuplicateSymbolException::forSymbol($this->scopeId, $key);
        }

        $symbol = new Symbol(
            $this->keys->symbolId($this->scopeId, $category, $name, $attributes),
            $category,
            $name,
            $this->scopeId,
            $attributes,
        );

        $this->byKey[$key] = $symbol;
        $this->byId[$symbol->symbolId()] = $symbol;

        return $symbol;
    }

    public function lookup(string $category, string $name): ?Symbol
    {
        return $this->byKey[$this->keys->localKey($category, $name)] ?? null;
    }

    public function lookupById(string $symbolId): ?Symbol
    {
        return $this->byId[$symbolId] ?? null;
    }

    public function has(string $category, string $name): bool
    {
        return isset($this->byKey[$this->keys->localKey($category, $name)]);
    }

    /**
     * @return array<int, Symbol>
     */
    public function byCategory(string $category): array
    {
        return array_values(array_filter(
            $this->byKey,
            static fn (Symbol $symbol): bool => $symbol->category() === $category,
        ));
    }

    /**
     * All symbols in this scope, in registration order.
     *
     * @return array<int, Symbol>
     */
    public function all(): array
    {
        return array_values($this->byKey);
    }

    public function count(): int
    {
        return count($this->byKey);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $symbols = array_map(static fn (Symbol $symbol): array => $symbol->toArray(), $this->all());
        usort($symbols, static fn (array $a, array $b): int => $a['symbol_id'] <=> $b['symbol_id']);

        return [
            'scope_id' => $this->scopeId,
            'symbols' => $symbols,
        ];
    }
}
