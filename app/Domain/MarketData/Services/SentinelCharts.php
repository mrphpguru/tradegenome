<?php

namespace App\Domain\MarketData\Services;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The owner's one-click chart restart (mockup 116, owner 14 Dec 2026): Laravel only ASKS. It merges market keys into the
 * Feed Guard's request file (storage/bot-sentinel/logs/viewer_restart_request.json, a JSON list, the same file
 * `feedguard restart-viewers` writes); the guard restarts the charts one at a time. State is read from the guard's
 * 30-s health file feed_health.json (markets.<name>.{port, state, guard}).
 */
final class SentinelCharts
{
    private function logs(): string
    {
        return rtrim((string) config('sentinel.logs_root'), '/');
    }

    /** @return list<array{key: string, name: string, state: string, tone: string}> */
    public function rows(): array
    {
        $health = json_decode((string) @file_get_contents($this->logs().'/feed_health.json'), true) ?: [];
        $fresh = isset($health['checked_utc']) && CarbonImmutable::parse($health['checked_utc'])->gt(CarbonImmutable::now()->subMinutes(2));
        $byPort = collect($health['markets'] ?? [])->keyBy(fn ($m) => (int) ($m['port'] ?? 0));
        $queued = $this->pending();

        return collect($this->markets())->map(function ($m) use ($byPort, $fresh, $queued) {
            $h = $byPort->get((int) $m['port']);
            [$state, $tone] = match (true) {
                ! $fresh => ['Feed Guard not reporting', 'warn'],
                $h === null => ['Not watched', 'off'],
                ($h['guard'] ?? null) === 'restarting' => ['Restarting', 'busy'],
                ($h['guard'] ?? null) === 'queued for restart', in_array('all', $queued, true), in_array($m['key'], $queued, true) => ['Waiting its turn', 'off'],
                ($h['guard'] ?? null) === 'fixing' => ['Being fixed by the Feed Guard', 'warn'],
                ($h['state'] ?? '') === 'NO ANSWER' => ['Not answering', 'down'],
                default => ['Live', 'ok'],
            };

            return ['key' => $m['key'], 'name' => $m['name'], 'state' => $state, 'tone' => $tone];
        })->values()->all();
    }

    /** @param list<string> $keys market keys, or ['all'] */
    public function restart(array $keys, string $by): array
    {
        $known = array_column($this->markets(), 'key');
        foreach ($keys as $k) {
            if ($k !== 'all' && ! in_array($k, $known, true)) {
                throw new InvalidArgumentException('Unknown chart: '.$k);
            }
        }
        $merged = array_values(array_unique([...$this->pending(), ...$keys]));
        $file = $this->logs().'/viewer_restart_request.json';
        file_put_contents($file.'.tmp', json_encode($merged));
        rename($file.'.tmp', $file);
        file_put_contents($this->logs().'/viewer_restart_asked.json', json_encode(['by' => $by, 'at' => now()->toIso8601String(), 'keys' => $keys]));

        return $merged;
    }

    /** @return array{by: string, at: CarbonImmutable}|null */
    public function lastAsked(): ?array
    {
        $d = json_decode((string) @file_get_contents($this->logs().'/viewer_restart_asked.json'), true);

        return isset($d['by'], $d['at']) ? ['by' => (string) $d['by'], 'at' => CarbonImmutable::parse($d['at'])] : null;
    }

    public function busy(): bool
    {
        return $this->pending() !== [] || collect($this->rows())->contains(fn ($r) => in_array($r['tone'], ['busy'], true) || $r['state'] === 'Waiting its turn');
    }

    /** @return list<string> */
    private function pending(): array
    {
        $d = json_decode((string) @file_get_contents($this->logs().'/viewer_restart_request.json'), true);

        return is_array($d) ? array_map('strval', $d) : [];
    }

    /** Charts that run (config/markets.json); paused viewers (BTC, ETH since 4 Dec) are left out by config. */
    private function markets(): array
    {
        $paused = (array) config('sentinel.paused_viewers', ['btc', 'eth']);
        $all = json_decode((string) @file_get_contents(base_path('config/markets.json')), true)['markets'] ?? [];

        return array_values(array_filter($all, fn ($m) => isset($m['key'], $m['port']) && ! in_array($m['key'], $paused, true)));
    }
}
