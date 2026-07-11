<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\StrategyCompiler\Support\Resolution;

use App\Domain\StrategyCompiler\Resolution\Reference;
use App\Domain\StrategyCompiler\Resolution\ResolutionContext;
use App\Domain\StrategyCompiler\Resolution\Resolver;
use App\Domain\StrategyCompiler\SymbolTable\Symbol;

/**
 * Test resolver that handles a single category and returns a preset symbol
 * (or null), used to exercise resolver composition / ordering / fall-through.
 */
final class FixedResolver implements Resolver
{
    public function __construct(
        private readonly string $name,
        private readonly string $category,
        private readonly ?Symbol $symbol,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function canResolve(Reference $reference): bool
    {
        return $reference->category() === $this->category;
    }

    public function resolve(Reference $reference, ResolutionContext $context): ?Symbol
    {
        return $this->symbol;
    }
}
