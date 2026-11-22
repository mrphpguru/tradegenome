<?php

namespace App\Domain\MarketData\Retention;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * option_chain_strikes in month partitions (docs/TODO.md 6g): ~1 M rows a day, kept forever on the T40, so a month must
 * be a unit that can later be compressed or moved to columnar files without touching the rest, and recent reads stay
 * small. Strikes carry no time column; ids only grow, so a month is the id range of the strikes STORED that month
 * (from their captures' created_at), and the current month is the open partition `pmax`.
 *
 *   plan()   pure: month boundaries → the PARTITION BY clause (tested without MySQL)
 *   roll()   at a month's end: split the finished month off `pmax`; idempotent, catches up a missed month
 */
final class StrikePartitions
{
    public const TABLE = 'option_chain_strikes';

    /**
     * @param  array<string, int>  $starts  month 'YYYYMM' → the first strike id stored in it, ascending; the last one is
     *                                     the open month
     */
    public static function plan(array $starts): string
    {
        $months = array_keys($starts);
        $parts = [];
        for ($i = 0; $i < count($months) - 1; $i++) {
            $parts[] = "PARTITION p{$months[$i]} VALUES LESS THAN ({$starts[$months[$i + 1]]})";
        }
        $parts[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';

        return 'PARTITION BY RANGE (id) ('.implode(', ', $parts).')';
    }

    /** @return array<string, int> month → first strike id stored in it, from the first month with strikes to now */
    public static function monthStarts(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $first = DB::table('option_chain_captures')->min('created_at');
        if ($first === null) {
            return [$now->format('Ym') => 1];
        }
        $starts = [];
        for ($m = CarbonImmutable::parse($first)->startOfMonth(); $m <= $now; $m = $m->addMonth()) {
            $capture = DB::table('option_chain_captures')->where('created_at', '>=', $m)->min('id');
            $id = $capture === null ? null : DB::table(self::TABLE)->where('capture_id', '>=', $capture)->min('id');
            if ($id !== null) {
                $starts[$m->format('Ym')] = (int) $id;
            }
        }

        return $starts ?: [$now->format('Ym') => 1];
    }

    /** @return list<string> partition names, in order */
    public static function partitions(): array
    {
        // aliased: MySQL 8 returns information_schema columns in upper case (PARTITION_NAME)
        return collect(DB::select('SELECT partition_name AS name FROM information_schema.partitions WHERE table_schema = ? '
            .'AND table_name = ? AND partition_name IS NOT NULL ORDER BY partition_ordinal_position', [DB::getDatabaseName(), self::TABLE]))
            ->pluck('name')->all();
    }

    /**
     * Close the finished month(s): split `pmax` at the first strike stored this month. Returns the partition created,
     * or null when there is nothing to close (already rolled, or no strikes yet this month).
     */
    public static function roll(?CarbonImmutable $now = null): ?string
    {
        $now ??= CarbonImmutable::now('UTC');
        $existing = self::partitions();
        if ($existing === []) {
            return null;  // not partitioned (SQLite, or before the migration)
        }
        $last = collect($existing)->reject(fn ($p) => $p === 'pmax')->last();
        $closing = $now->subMonth()->format('Ym');
        if ($last !== null && substr($last, 1) >= $closing) {
            return null;
        }
        $starts = self::monthStarts($now);
        $boundary = $starts[$now->format('Ym')] ?? null;
        if ($boundary === null) {
            return null;  // no strike stored this month yet: try again on the next run
        }
        $name = 'p'.$closing;
        DB::statement('ALTER TABLE '.self::TABLE." REORGANIZE PARTITION pmax INTO (PARTITION {$name} VALUES LESS THAN ({$boundary}), "
            .'PARTITION pmax VALUES LESS THAN MAXVALUE)');

        return $name;
    }
}
