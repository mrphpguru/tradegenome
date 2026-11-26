<?php

namespace App\Domain\AutoTrade\Support;

/**
 * The strategies Sentinel runs and the markets each one is live on, read from Sentinel's own registry
 * (bots/tradegenome_sentinel/strategies/registry.json, doc 49). Sentinel owns the list; this only reads it.
 * Retired strategies are left out. A missing or broken file gives an empty list.
 */
final class SentinelStrategyCatalog
{
    /** @return array<string, array{name: string, timeframe: ?string, markets: array<string, string>}> */
    public function strategies(): array
    {
        $registry = $this->registry();
        $labels = [];
        foreach ($registry['markets'] ?? [] as $m) {
            if (is_array($m) && isset($m['key'])) {
                $labels[(string) $m['key']] = (string) ($m['label'] ?? $m['key']);
            }
        }
        $out = [];
        foreach ($registry['strategies'] ?? [] as $s) {
            if (! is_array($s) || ! isset($s['id']) || ($s['status'] ?? null) === 'retired') {
                continue;
            }
            $markets = [];
            foreach (array_keys((array) ($s['markets'] ?? [])) as $key) {
                if (($s['markets'][$key]['status'] ?? null) !== 'retired') {
                    $markets[(string) $key] = $labels[$key] ?? strtoupper((string) $key);
                }
            }
            $out[(string) $s['id']] = ['name' => (string) ($s['name'] ?? $s['id']), 'timeframe' => $s['timeframe'] ?? null, 'markets' => $markets];
        }

        return $out;
    }

    public function has(string $strategy, ?string $market = null): bool
    {
        $all = $this->strategies();

        return isset($all[$strategy]) && ($market === null || isset($all[$strategy]['markets'][$market]));
    }

    private function registry(): array
    {
        $path = (string) config('sentinel.registry_path');
        if ($path === '' || ! is_file($path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }
}
