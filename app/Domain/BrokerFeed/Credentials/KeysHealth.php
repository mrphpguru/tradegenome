<?php

namespace App\Domain\BrokerFeed\Credentials;

/**
 * What the Feed Guard's key watch saw last (bots/tradegenome_sentinel/feedguard/keys.py writes keys_health.json every
 * check): per key ok or the refusal and since when, this line's public IP, and the check's age. Read-only.
 */
final class KeysHealth
{
    /** @return array{keys: array<string, array{ok: bool, why: ?string, since: ?string}>, ip: ?string, checked_at: ?string, age_s: ?int} */
    public function read(): array
    {
        $p = rtrim((string) config('sentinel.logs_root'), '/').'/keys_health.json';
        $d = is_file($p) ? (json_decode((string) @file_get_contents($p), true) ?: []) : [];

        return ['keys' => (array) ($d['keys'] ?? []), 'ip' => $d['ip'] ?? null, 'checked_at' => $d['checked_at'] ?? null,
            'age_s' => is_file($p) ? time() - (int) filemtime($p) : null];
    }
}
