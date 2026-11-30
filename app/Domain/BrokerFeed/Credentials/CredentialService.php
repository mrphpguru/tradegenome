<?php

namespace App\Domain\BrokerFeed\Credentials;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** The only writer of API keys (docs/api-work/19_BROKER_CONNECTIONS.md §2): write-only, encrypted, every change logged. */
final class CredentialService
{
    /** @param array<string, string> $values field => value (every field of the slot, trimmed, non-empty) */
    public function replace(string $slot, array $values, ?int $userId, string $channel = 'panel'): BrokerCredentialChange
    {
        $def = CredentialCatalog::managed($slot) ?? throw new InvalidArgumentException('this key is not kept in TradeGenome yet');
        $clean = [];
        foreach ($def['fields'] as $field => $label) {
            $v = trim((string) ($values[$field] ?? ''));
            if ($v === '' || strlen($v) > 512 || preg_match('/\s/', $v)) {
                throw new InvalidArgumentException($label.': paste the value exactly, without spaces');
            }
            $clean[$field] = $v;
        }

        return DB::transaction(function () use ($slot, $clean, $userId, $channel) {
            $row = BrokerCredential::query()->where('slot', $slot)->lockForUpdate()->first();
            $old = $row?->key_last4;
            $new = substr(reset($clean), -4);
            BrokerCredential::query()->updateOrCreate(['slot' => $slot],
                ['fields' => $clean, 'key_last4' => $new, 'updated_by' => $userId]);

            return BrokerCredentialChange::query()->create(['slot' => $slot, 'user_id' => $userId, 'old_last4' => $old,
                'new_last4' => $new, 'channel' => $channel]);
        });
    }

    /** @return array<string, string>|null the values, for Sentinel on this machine only (never a browser) */
    public function values(string $slot): ?array
    {
        if (CredentialCatalog::managed($slot) === null) {
            return null;
        }

        return BrokerCredential::query()->where('slot', $slot)->first()?->fields;
    }
}
