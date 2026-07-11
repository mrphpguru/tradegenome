<?php

declare(strict_types=1);

namespace App\Domain\StrategyCompiler\Registry;

use App\Domain\StrategyCompiler\Contracts\Pass;
use InvalidArgumentException;
use RuntimeException;

/**
 * PassRegistry is the catalog of pass *types* available to the compiler.
 *
 * It stores class-strings (not instances) keyed by the pass name, enforces
 * unique names, and can be frozen so the pass set is immutable after
 * initialization. Instances are created on demand (fresh per call) so that
 * passes never carry state between runs.
 */
final class PassRegistry
{
    /**
     * @var array<string, class-string<Pass>> name => pass class
     */
    private array $passes = [];

    private bool $frozen = false;

    /**
     * Register a pass type by its class-string.
     *
     * @param  class-string<Pass>  $passClass
     *
     * @throws RuntimeException When the registry is frozen.
     * @throws InvalidArgumentException When the class is not a Pass, or its name collides.
     */
    public function register(string $passClass): void
    {
        if ($this->frozen) {
            throw new RuntimeException('Cannot register a pass: the PassRegistry is frozen.');
        }

        if (! is_a($passClass, Pass::class, true)) {
            throw new InvalidArgumentException(
                sprintf('Class "%s" does not implement %s.', $passClass, Pass::class)
            );
        }

        // Instantiate once to read the pass's stable name for the uniqueness key.
        // Fresh instances are created again at run time (see instances()).
        $name = (new $passClass)->name();

        if (isset($this->passes[$name])) {
            throw new InvalidArgumentException(sprintf('A pass named "%s" is already registered.', $name));
        }

        $this->passes[$name] = $passClass;
    }

    /**
     * Freeze the registry. After this, register() throws.
     */
    public function freeze(): void
    {
        $this->frozen = true;
    }

    public function isFrozen(): bool
    {
        return $this->frozen;
    }

    public function has(string $name): bool
    {
        return isset($this->passes[$name]);
    }

    public function count(): int
    {
        return count($this->passes);
    }

    /**
     * Registered pass class-strings, keyed by name.
     *
     * @return array<string, class-string<Pass>>
     */
    public function passClasses(): array
    {
        return $this->passes;
    }

    /**
     * Fresh pass instances for every registered type.
     *
     * Instantiated on demand so the caller (PassRunner) gets stateless passes.
     * TODO(Sprint 2): resolve through the container once passes take dependencies.
     *
     * @return array<int, Pass>
     */
    public function instances(): array
    {
        return array_values(array_map(
            static fn (string $passClass): Pass => new $passClass,
            $this->passes
        ));
    }
}
