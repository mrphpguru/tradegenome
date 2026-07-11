<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\SymbolTable;

use InvalidArgumentException;

/**
 * SymbolTable is the authoritative, scoped registry of all compiler symbols and
 * the foundation of the semantic layer.
 *
 * It maintains a tree of nested {@see SymbolScope}s, each backed by a flat
 * {@see SymbolRegistry}, and resolves names lexically (a scope sees its own
 * symbols and those of its ancestors, with inner scopes shadowing outer ones).
 * Registration is deterministic and rejects duplicates; lookups are immutable.
 *
 * It is domain-neutral (no trading assumptions), depends only on its own value
 * objects, and has no Laravel dependencies. Isolation between compilations is
 * structural: each SymbolTable instance is independent.
 */
final class SymbolTable
{
    public const ROOT_SCOPE = 'root';

    /** @var array<string, SymbolScope> scopeId => scope */
    private array $scopes = [];

    /** @var array<string, SymbolRegistry> scopeId => registry */
    private array $registries = [];

    /** @var array<string, Symbol> symbolId => symbol (global index) */
    private array $byId = [];

    private readonly SymbolKeyGenerator $keys;

    public function __construct(?SymbolKeyGenerator $keys = null)
    {
        $this->keys = $keys ?? new SymbolKeyGenerator;

        $root = new SymbolScope(self::ROOT_SCOPE, self::ROOT_SCOPE, null);
        $this->scopes[self::ROOT_SCOPE] = $root;
        $this->registries[self::ROOT_SCOPE] = new SymbolRegistry(self::ROOT_SCOPE, $this->keys);
    }

    public function rootScopeId(): string
    {
        return self::ROOT_SCOPE;
    }

    /**
     * Declare a nested scope under an existing parent (default: root).
     *
     * @throws InvalidArgumentException When the parent scope is unknown or the name is empty.
     * @throws DuplicateSymbolException When the scope already exists.
     */
    public function declareScope(string $name, string $parentId = self::ROOT_SCOPE): SymbolScope
    {
        if (! isset($this->scopes[$parentId])) {
            throw new InvalidArgumentException(sprintf('Unknown parent scope "%s".', $parentId));
        }
        if ($name === '') {
            throw new InvalidArgumentException('Scope name must be non-empty.');
        }

        $scopeId = $parentId.'/'.$name;
        if (isset($this->scopes[$scopeId])) {
            throw DuplicateSymbolException::forScope($scopeId);
        }

        $scope = new SymbolScope($scopeId, $name, $parentId);
        $this->scopes[$scopeId] = $scope;
        $this->registries[$scopeId] = new SymbolRegistry($scopeId, $this->keys);

        return $scope;
    }

    /**
     * Register a symbol in a scope.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws InvalidArgumentException When the scope is unknown or names are empty.
     * @throws DuplicateSymbolException When the symbol already exists in the scope.
     */
    public function register(string $scopeId, string $category, string $name, array $attributes = []): Symbol
    {
        $symbol = $this->registryFor($scopeId)->register($category, $name, $attributes);
        $this->byId[$symbol->symbolId()] = $symbol;

        return $symbol;
    }

    /**
     * Look up a name in a scope only (no ancestor walk).
     */
    public function lookupLocal(string $scopeId, string $category, string $name): ?Symbol
    {
        return $this->registryFor($scopeId)->lookup($category, $name);
    }

    /**
     * Resolve a name lexically: the scope, then its ancestors, returning the
     * nearest match (inner scopes shadow outer ones), or null.
     */
    public function lookup(string $scopeId, string $category, string $name): ?Symbol
    {
        $current = $scopeId;

        while ($current !== null) {
            $found = $this->registryFor($current)->lookup($category, $name);
            if ($found !== null) {
                return $found;
            }
            $current = $this->scopes[$current]->parentId();
        }

        return null;
    }

    public function lookupById(string $symbolId): ?Symbol
    {
        return $this->byId[$symbolId] ?? null;
    }

    public function hasScope(string $scopeId): bool
    {
        return isset($this->scopes[$scopeId]);
    }

    /**
     * @return array<int, SymbolScope>
     */
    public function scopes(): array
    {
        return array_values($this->scopes);
    }

    /**
     * @return array<int, Symbol>
     */
    public function symbolsInScope(string $scopeId): array
    {
        return $this->registryFor($scopeId)->all();
    }

    /**
     * All symbols across every scope, in registration order.
     *
     * @return array<int, Symbol>
     */
    public function all(): array
    {
        return array_values($this->byId);
    }

    /**
     * @return array<int, Symbol>
     */
    public function byCategory(string $category): array
    {
        return array_values(array_filter(
            $this->byId,
            static fn (Symbol $symbol): bool => $symbol->category() === $category,
        ));
    }

    public function count(): int
    {
        return count($this->byId);
    }

    /**
     * Deterministic serialization of the whole table (scopes + symbols),
     * ordered by scope id and symbol id.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $registries = array_map(
            static fn (SymbolRegistry $registry): array => $registry->toArray(),
            array_values($this->registries),
        );
        usort($registries, static fn (array $a, array $b): int => $a['scope_id'] <=> $b['scope_id']);

        $scopes = array_map(static fn (SymbolScope $scope): array => $scope->toArray(), $this->scopes());
        usort($scopes, static fn (array $a, array $b): int => $a['scope_id'] <=> $b['scope_id']);

        return [
            'scopes' => $scopes,
            'registries' => $registries,
        ];
    }

    private function registryFor(string $scopeId): SymbolRegistry
    {
        if (! isset($this->registries[$scopeId])) {
            throw new InvalidArgumentException(sprintf('Unknown scope "%s".', $scopeId));
        }

        return $this->registries[$scopeId];
    }
}
