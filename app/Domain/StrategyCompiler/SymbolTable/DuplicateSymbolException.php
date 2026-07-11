<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\SymbolTable;

use RuntimeException;

/**
 * Raised when a symbol or scope would duplicate an existing one. Duplicate
 * registration is always rejected (never silently merged).
 */
final class DuplicateSymbolException extends RuntimeException
{
    public static function forSymbol(string $scopeId, string $localKey): self
    {
        return new self(sprintf('Symbol "%s" is already registered in scope "%s".', $localKey, $scopeId));
    }

    public static function forScope(string $scopeId): self
    {
        return new self(sprintf('Scope "%s" is already declared.', $scopeId));
    }
}
