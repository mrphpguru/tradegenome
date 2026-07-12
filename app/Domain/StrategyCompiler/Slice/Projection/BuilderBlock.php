<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Slice\Projection;

/**
 * BuilderBlock is one node of the Builder Projection — a nested, human-labelled
 * block tree the Strategy Compiler (Labs) page renders trader-first.
 *
 * MVP-001 VALIDATION SCAFFOLDING — removable with the rest of `Slice/`.
 */
final class BuilderBlock
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<int, BuilderBlock>  $children
     */
    public function __construct(
        private readonly string $type,
        private readonly string $label,
        private readonly array $attributes,
        private readonly array $children,
    ) {}

    public function type(): string
    {
        return $this->type;
    }

    public function label(): string
    {
        return $this->label;
    }

    /**
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return $this->attributes;
    }

    /**
     * @return array<int, BuilderBlock>
     */
    public function children(): array
    {
        return $this->children;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'label' => $this->label,
            'attributes' => $this->attributes,
            'children' => array_map(static fn (BuilderBlock $b): array => $b->toArray(), $this->children),
        ];
    }
}
