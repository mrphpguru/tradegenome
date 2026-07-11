<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\SymbolTable;

/**
 * SymbolKeyGenerator produces deterministic, readable symbol keys and
 * deterministic, content-addressed symbol ids.
 *
 * - `localKey` is the human-readable dedup key *within a scope*: `category:name`.
 * - `symbolId` is a content hash over `scope + category + name + attributes`, so
 *   the same symbol in the same scope always gets the same id, and ids are
 *   globally unique across scopes. Attributes are canonicalized (recursive
 *   key-sort) so attribute key ordering never affects identity.
 */
final class SymbolKeyGenerator
{
    private const ID_PREFIX = 'sym_';

    /**
     * Readable dedup key, unique within a scope.
     */
    public function localKey(string $category, string $name): string
    {
        return $category.':'.$name;
    }

    /**
     * Deterministic content-addressed id, unique across scopes.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function symbolId(string $scopeId, string $category, string $name, array $attributes): string
    {
        return self::ID_PREFIX.hash('sha256', (string) json_encode([
            'scope' => $scopeId,
            'category' => $category,
            'name' => $name,
            'attributes' => $this->canonicalize($attributes),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Recursively key-sort associative arrays so key ordering does not affect
     * identity. Lists and scalars keep their order.
     */
    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = array_is_list($value);

        $canonical = [];
        foreach ($value as $key => $item) {
            $canonical[$key] = $this->canonicalize($item);
        }

        if (! $isList) {
            ksort($canonical);
        }

        return $canonical;
    }
}
