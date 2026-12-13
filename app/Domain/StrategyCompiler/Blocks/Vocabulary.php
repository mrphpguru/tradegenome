<?php

namespace App\Domain\StrategyCompiler\Blocks;

use RuntimeException;

/**
 * The rule blocks (SB-3, Vocabulary Registry v1). One owner: contracts/strategy_vocabulary.json, which Sentinel also
 * reads for the Gemini prompt and its coverage check.
 */
final class Vocabulary
{
    private static ?array $cache = null;

    public function __construct(private readonly ?array $data = null)
    {
    }

    public static function path(): string
    {
        return base_path('contracts/strategy_vocabulary.json');
    }

    public function all(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        return self::$cache ??= json_decode((string) file_get_contents(self::path()), true)
            ?? throw new RuntimeException('contracts/strategy_vocabulary.json is not valid JSON');
    }

    public function version(): int
    {
        return (int) $this->all()['vocabulary_version'];
    }

    public function block(string $name): ?array
    {
        return $this->all()['blocks'][$name] ?? null;
    }

    /** @return list<string> */
    public function timeframes(): array
    {
        return $this->all()['timeframes'];
    }

    /** @return list<string> */
    public function markets(): array
    {
        return $this->all()['markets'];
    }
}
