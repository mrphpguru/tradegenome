<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\SymbolTable;

/**
 * SymbolScope is an immutable descriptor of one scope in the symbol table's
 * scope tree. Scopes nest via `parentId`; the root scope has none.
 *
 * Scope ids are deterministic paths (e.g. `root`, `root/entry`,
 * `root/entry/leg`), so an identical scope structure always yields identical
 * ids.
 */
final class SymbolScope
{
    public function __construct(
        private readonly string $scopeId,
        private readonly string $name,
        private readonly ?string $parentId,
    ) {}

    public function scopeId(): string
    {
        return $this->scopeId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function parentId(): ?string
    {
        return $this->parentId;
    }

    public function isRoot(): bool
    {
        return $this->parentId === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'scope_id' => $this->scopeId,
            'name' => $this->name,
            'parent_id' => $this->parentId,
        ];
    }
}
