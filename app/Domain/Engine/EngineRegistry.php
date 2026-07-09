<?php

namespace App\Domain\Engine;

use App\Domain\Engine\Contracts\Engine;

/**
 * The registry of deterministic engines on the platform (docs/engine-platform). Engine discovery +
 * provider registration: engines register here (in DomainServiceProvider), and consumers find them by
 * namespace and read their Manifests. Same code-as-config pattern as every other registry in the
 * platform. Price Structure is Engine #1; Option Structure registers here later with no change to this
 * class — adding an engine is one more entry in the constructor array.
 */
final class EngineRegistry
{
    /** @var array<string,Engine> namespace => engine */
    private array $engines = [];

    /** @param Engine[] $engines */
    public function __construct(array $engines)
    {
        foreach ($engines as $engine) {
            $this->engines[$engine->namespace()] = $engine;
        }
    }

    /** @return Engine[] */
    public function all(): array
    {
        return array_values($this->engines);
    }

    public function get(string $namespace): ?Engine
    {
        return $this->engines[$namespace] ?? null;
    }

    public function has(string $namespace): bool
    {
        return isset($this->engines[$namespace]);
    }

    /** @return string[] */
    public function namespaces(): array
    {
        return array_keys($this->engines);
    }
}
