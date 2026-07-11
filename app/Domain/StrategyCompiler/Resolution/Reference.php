<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Resolution;

use App\Domain\StrategyCompiler\SymbolTable\Symbol;

/**
 * Reference is an immutable, domain-neutral symbolic reference to be resolved
 * against the Symbol Table: a `category` + `name` (matching a {@see Symbol}),
 * plus an optional `origin` used only for diagnostics/traceability.
 *
 * It carries no trading meaning — indicator/market references are just
 * references with a particular category, added by later stories.
 */
final class Reference
{
    public function __construct(
        private readonly string $category,
        private readonly string $name,
        private readonly ?string $origin = null,
    ) {}

    public function category(): string
    {
        return $this->category;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Where this reference came from (e.g. a node id or source hint). Diagnostics only.
     */
    public function origin(): ?string
    {
        return $this->origin;
    }

    /**
     * Readable label used in diagnostics: `category:name`.
     */
    public function label(): string
    {
        return $this->category.':'.$this->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'category' => $this->category,
            'name' => $this->name,
            'origin' => $this->origin,
        ];
    }
}
