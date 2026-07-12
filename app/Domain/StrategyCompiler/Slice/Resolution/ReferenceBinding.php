<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Resolution;

use App\Domain\StrategyCompiler\Resolution\Reference;

/**
 * ReferenceBinding pairs a {@see Reference} extracted from the AST with the
 * symbol attributes it should be populated/resolved with. It is the single
 * place the slice's node → symbol mapping is expressed.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class ReferenceBinding
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        private readonly Reference $reference,
        private readonly array $attributes,
    ) {}

    public function reference(): Reference
    {
        return $this->reference;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }
}
