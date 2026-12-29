<?php

namespace App\Domain\Strategy\Support;

/**
 * Where a market's Sentinel chart lives, from the one app map (config/app_map.json markets_path + config/markets.json;
 * no hard-coded hosts): the app path for the https address and the local port for the http one (the page swaps it in,
 * like the header's Sentinel link). Rule-format market keys (vocabulary) map to registry keys here.
 */
final class ViewerLink
{
    private const IR_TO_REGISTRY = ['ng' => 'natgas'];

    /** A rule's market key (vocabulary) as Sentinel's registry names it. */
    public static function market(string $irMarket): string
    {
        return self::IR_TO_REGISTRY[$irMarket] ?? $irMarket;
    }

    /** @return array{path: string, port: int}|null */
    public static function for(string $irMarket, string $query = ''): ?array
    {
        $key = self::market($irMarket);
        $markets = json_decode((string) @file_get_contents(base_path('config/markets.json')), true)['markets'] ?? [];
        $map = json_decode((string) @file_get_contents(base_path('config/app_map.json')), true) ?? [];
        foreach ($markets as $m) {
            if (($m['key'] ?? null) === $key) {
                $path = str_replace('{slug}', $m['slug'], $map['markets_path'] ?? '/s/{slug}/');

                return ['path' => $path.($query !== '' ? '?'.ltrim($query, '?') : ''), 'port' => (int) $m['port']];
            }
        }

        return null;
    }
}
