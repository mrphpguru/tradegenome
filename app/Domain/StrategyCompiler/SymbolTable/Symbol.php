<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\SymbolTable;

/**
 * Symbol is an immutable, content-identified entry in the compiler's symbol
 * table — the atomic unit of the semantic layer.
 *
 * It is deliberately domain-neutral: a symbol has an identity, a category (an
 * open string tag), a name (unique within its scope + category), the scope it
 * belongs to, and a free-form attributes bag. Trading-specific kinds
 * (indicator, market, session, …) and their semantics are added by later
 * stories as categories + attributes; the foundation makes no such assumption.
 *
 * There is no `usageCount` (that would be mutable state) and no `createdAt`
 * (that would make identity/serialization non-deterministic): a symbol is
 * defined purely by its content.
 */
final class Symbol
{
    /**
     * @param  string  $symbolId  Deterministic, content-addressed identity.
     * @param  string  $category  Open category tag (e.g. later: "indicator").
     * @param  string  $name  Name, unique within (scope, category).
     * @param  string  $scopeId  The scope this symbol was declared in.
     * @param  array<string, mixed>  $attributes  Free-form, domain-neutral metadata.
     */
    public function __construct(
        private readonly string $symbolId,
        private readonly string $category,
        private readonly string $name,
        private readonly string $scopeId,
        private readonly array $attributes = [],
    ) {}

    public function symbolId(): string
    {
        return $this->symbolId;
    }

    public function category(): string
    {
        return $this->category;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function scopeId(): string
    {
        return $this->scopeId;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'symbol_id' => $this->symbolId,
            'category' => $this->category,
            'name' => $this->name,
            'scope_id' => $this->scopeId,
            'attributes' => $this->attributes,
        ];
    }
}
