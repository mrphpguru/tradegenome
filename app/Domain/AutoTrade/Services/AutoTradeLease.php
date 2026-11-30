<?php

namespace App\Domain\AutoTrade\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The single-runner lease (99_AUTO_TRADE_EXECUTION.md §4). One row: the machine that may send. The auto job asks every
 * few seconds with its host name: the holder gets "held" and its heartbeat is stamped; any other machine gets "not
 * held", whatever the age of the holder's heartbeat — a lease is never taken over by asking, only moved by `set()`
 * (the artisan command on the machine).
 */
final class AutoTradeLease
{
    /** @return array{held: bool, holder: ?string, since: ?string} */
    public function beat(string $host, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($host, $now) {
            $row = DB::table('auto_trade_lease')->lockForUpdate()->first();
            if ($row === null) {
                return ['held' => false, 'holder' => null, 'since' => null];
            }
            $held = hash_equals((string) $row->holder, $host);
            if ($held) {
                DB::table('auto_trade_lease')->where('id', $row->id)->update(['heartbeat_at' => $now, 'updated_at' => $now]);
            }

            return ['held' => $held, 'holder' => $row->holder, 'since' => CarbonImmutable::parse($row->since)->toIso8601String()];
        });
    }

    /** Moves the lease to $host (the artisan command only). Returns the previous holder. */
    public function set(string $host, ?CarbonImmutable $now = null): ?string
    {
        $now ??= CarbonImmutable::now('UTC');

        return DB::transaction(function () use ($host, $now) {
            $row = DB::table('auto_trade_lease')->lockForUpdate()->first();
            if ($row === null) {
                DB::table('auto_trade_lease')->insert(['holder' => $host, 'since' => $now, 'created_at' => $now, 'updated_at' => $now]);

                return null;
            }
            DB::table('auto_trade_lease')->where('id', $row->id)->update(['holder' => $host, 'since' => $now, 'heartbeat_at' => null,
                'updated_at' => $now]);

            return $row->holder;
        });
    }

    /** @return array{holder: ?string, since: ?string, heartbeat_at: ?string} */
    public function show(): array
    {
        $row = DB::table('auto_trade_lease')->first();

        return ['holder' => $row?->holder, 'since' => $row?->since, 'heartbeat_at' => $row?->heartbeat_at];
    }
}
