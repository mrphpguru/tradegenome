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
    /**
     * The rule's settings given in price points (vocabulary unit "price points", e.g. a 5-point stop): they mean a
     * different size on another market, so a rule moved there must ask for them again (owner 23 Dec 2026).
     *
     * @return list<array{path: string, block: string, param: string, value: float}>
     */
    public function pricePoints(array $ir): array
    {
        $out = [];
        $walk = function (array $b, string $path) use (&$out) {
            $def = $this->block((string) ($b['block'] ?? ''));
            foreach ($def['params'] ?? [] as $k => $spec) {
                $v = $b['params'][$k] ?? null;
                $chosen = true;  // a setting named in some choice's words ("{points} pts from entry") counts only under that choice
                foreach ($def['params'] as $ek => $es) {
                    $named = array_filter($es['words'] ?? [], fn ($w) => is_string($w) && str_contains($w, '{'.$k.'}'));
                    if (($es['type'] ?? null) === 'enum' && $named !== []) {
                        $chosen = $chosen && isset($named[$b['params'][$ek] ?? $es['default'] ?? null]);
                    }
                }
                if (($spec['type'] ?? null) === 'marks') {  // round numbers: the step fits one market's prices only
                    foreach (preg_grep('/^round:/', (array) $v) as $r) {
                        $out[] = ['path' => $path.'.params.'.$k, 'block' => (string) $b['block'], 'param' => $k, 'value' => (float) substr($r, 6)];
                    }

                    continue;
                }
                if ($chosen && in_array($spec['unit'] ?? null, ['price points', 'points'], true) && is_numeric($v) && (float) $v != 0.0) {
                    $out[] = ['path' => $path.'.params.'.$k, 'block' => (string) $b['block'], 'param' => $k, 'value' => (float) $v];
                }
            }
        };
        foreach (['entry', 'stop', 'target'] as $part) {
            if (is_array($ir[$part] ?? null) && isset($ir[$part]['block'])) {
                $walk($ir[$part], $part);
            }
        }
        foreach (['setup', 'exits', 'manage'] as $part) {
            foreach (is_array($ir[$part] ?? null) ? $ir[$part] : [] as $i => $b) {
                if (is_array($b) && isset($b['block'])) {
                    $walk($b, $part.'.'.$i);
                }
            }
        }
        foreach ($ir['ways'] ?? [] as $w => $way) {
            foreach ($way['all'] ?? [] as $i => $b) {
                $walk($b, 'ways.'.$w.'.all.'.$i);
            }
        }

        return $out;
    }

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
