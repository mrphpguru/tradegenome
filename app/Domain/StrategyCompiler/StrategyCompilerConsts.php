<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler;

/**
 * Global constants for the Strategy Compiler.
 *
 * These constants are used throughout the compiler for versioning and consistency.
 */
final class StrategyCompilerConsts
{
    /**
     * The compiler version string.
     *
     * This version is attached to every Draft and Version for replay and auditability.
     * Increment this when the compiler's behavior changes materially.
     */
    public const COMPILER_VERSION = 'sc-1.0.0';

    /**
     * The default compiler version namespace.
     */
    public const COMPILER_NAMESPACE = 'sc';
}
