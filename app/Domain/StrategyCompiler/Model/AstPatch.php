<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * AstPatch represents a single patch to apply to an AST.
 *
 * Patches follow a JSON Patch-like model with path, operation, and value.
 * Immutable data class.
 */
final class AstPatch
{
    /**
     * @param  string  $path  JSON path to the node (e.g., "rules[0].condition")
     * @param  string  $operation  The operation: 'replace' | 'insert' | 'delete'
     * @param  mixed  $value  The value for replace/insert operations
     * @param  DateTimeImmutable  $timestamp  When the patch was created
     * @param  string  $editor  The user who created the patch
     */
    public function __construct(
        private readonly string $path,
        private readonly string $operation,
        private readonly mixed $value = null,
        private readonly DateTimeImmutable $timestamp = new DateTimeImmutable,
        private readonly string $editor = '',
    ) {
        if (! in_array($operation, ['replace', 'insert', 'delete'], true)) {
            throw new \InvalidArgumentException("Invalid operation: {$operation}");
        }
    }

    public function path(): string
    {
        return $this->path;
    }

    public function operation(): string
    {
        return $this->operation;
    }

    public function value(): mixed
    {
        return $this->value;
    }

    public function timestamp(): DateTimeImmutable
    {
        return $this->timestamp;
    }

    public function editor(): string
    {
        return $this->editor;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'operation' => $this->operation,
            'value' => $this->value,
            'timestamp' => $this->timestamp->format(DateTimeInterface::ATOM),
            'editor' => $this->editor,
        ];
    }
}
