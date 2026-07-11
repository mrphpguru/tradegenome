<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Model;

/**
 * SourceRef represents a reference to source code location.
 *
 * Used for auditability and error reporting.
 * Immutable data class.
 */
final class SourceRef
{
    /**
     * @param  string  $file  The source file path
     * @param  int  $line  The line number (1-indexed)
     * @param  int  $column  The column number (1-indexed)
     * @param  string|null  $source  Optional source text snippet
     */
    public function __construct(
        private readonly string $file,
        private readonly int $line,
        private readonly int $column,
        private readonly ?string $source = null,
    ) {}

    public function file(): string
    {
        return $this->file;
    }

    public function line(): int
    {
        return $this->line;
    }

    public function column(): int
    {
        return $this->column;
    }

    public function source(): ?string
    {
        return $this->source;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
            'column' => $this->column,
            'source' => $this->source,
        ];
    }
}
