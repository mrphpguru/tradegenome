<?php

namespace App\Domain\AutoTrade\Support;

/**
 * The strategies Sentinel runs and the markets each one is live on, read from Sentinel's own registry
 * (bots/tradegenome_sentinel/strategies/registry.json, doc 49). Sentinel owns the list; this only reads it.
 * Retired strategies are left out. A missing or broken file gives an empty list.
 */
final class SentinelStrategyCatalog
{
    /**
     * The registry's live strategies and only their LIVE markets (owner 27 Nov: automation is for what is live), with
     * how each enters (`entry`: market = at once, limit = a resting order; none = not automatable).
     *
     * @return array<string, array{name: string, timeframe: ?string, entry: ?string, markets: array<string, string>}>
     */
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
                if (($s['markets'][$key]['status'] ?? null) === 'live') {
                    $markets[(string) $key] = $labels[$key] ?? strtoupper((string) $key);
                }
            }
            $out[(string) $s['id']] = ['name' => (string) ($s['name'] ?? $s['id']), 'timeframe' => $s['timeframe'] ?? null,
                'entry' => isset($s['entry']) ? (string) $s['entry'] : null, 'markets' => $markets];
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

    /** Why this cell cannot be automated, or null when it can (Off is always allowed). */
    public function whyNotAutomatable(string $strategy, string $market, string $wallet): ?string
    {
        $s = $this->strategies()[$strategy] ?? null;
        if ($s === null || ! isset($s['markets'][$market])) {
            return 'not live on this market';
        }
        if ($s['entry'] !== RuleCatalog::AUTOMATABLE_ENTRY) {
            return $s['entry'] === 'limit'
                ? 'not available yet: limit-order entries need their own design'
                : 'not available: how it enters is not declared';
        }
        if (! isset(RuleCatalog::QTY_CEILING[$market][$wallet])) {
            return 'no max quantity for '.$s['markets'][$market].' in the '.$wallet.' wallet yet (set in code with your yes)';
        }

        return null;
    }
}
