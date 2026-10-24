<?php

namespace App\Console\Commands;

use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only audit of how execution and leg timestamps are stored (33_JOURNAL_TRADE_REVIEW.md §4). The app runs in UTC
 * and the analytics convert stored times from UTC to the trader's timezone, but the manual forms parse the typed local
 * time as UTC and the execution pages print stored values as-is — so a row may hold a true UTC instant or IST
 * wall-clock time. For every fill of an exchange with known hours the audit checks which reading puts it inside the
 * session, and proposes a correction per group. It never writes.
 */
class AuditExecutionTimestampsCommand extends Command
{
    protected $signature = 'executions:audit-timestamps {--user= : only this user id} {--json= : also write the report to this path}';

    protected $description = 'Read-only audit of execution / leg timestamp basis (UTC vs IST wall-clock); proposes corrections, changes nothing';

    /** Session hours in IST by market (weekdays). */
    private const SESSIONS = ['nse' => ['09:15', '15:30'], 'bse' => ['09:15', '15:30'], 'mcx' => ['09:00', '23:55']];
    private const PLACEHOLDERS = ['09:15', '15:30'];
    private const SHIFTED_PLACEHOLDERS = ['14:45', '21:00'];  // the placeholders moved +5h30m
    private const IST = 'Asia/Kolkata';

    public function handle(): int
    {
        $q = DB::table('trade_legs as l')->join('strategy_executions as e', 'e.id', '=', 'l.strategy_execution_id')
            ->select('e.id', 'e.user_id', 'e.market', 'e.symbol', 'e.imported_from', 'e.time_basis', 'l.executed_at')
            ->orderBy('e.id');
        if ($this->option('user')) {
            $q->where('e.user_id', (int) $this->option('user'));
        }
        $execs = [];
        foreach ($q->get() as $r) {
            $e = $execs[$r->id] ??= ['id' => $r->id, 'user_id' => $r->user_id, 'market' => $r->market, 'symbol' => $r->symbol,
                'source' => $r->imported_from ?? 'manual', 'time_basis' => $r->time_basis ?? 'unverified', 'legs' => 0,
                'inside_if_utc' => 0, 'inside_if_ist_wall' => 0, 'placeholder_times' => 0, 'shifted_placeholders' => 0, 'stored' => []];
            $stored = CarbonImmutable::parse($r->executed_at, 'UTC');
            $asUtc = $stored->setTimezone(self::IST)->format('H:i');
            $asWall = $stored->format('H:i');
            $e['legs']++;
            $e['inside_if_utc'] += (int) $this->inside($r->market, $asUtc);
            $e['inside_if_ist_wall'] += (int) $this->inside($r->market, $asWall);
            $e['placeholder_times'] += (int) in_array($asWall, self::PLACEHOLDERS, true);
            $e['shifted_placeholders'] += (int) in_array($asWall, self::SHIFTED_PLACEHOLDERS, true);
            $e['stored'][] = $stored->format('Y-m-d H:i');
            $execs[$r->id] = $e;
        }

        $groups = [];
        foreach ($execs as $e) {
            [$e['finding'], $e['proposal']] = $this->judge($e);
            $key = "{$e['user_id']}|{$e['market']}|{$e['source']}|{$e['finding']}";
            $g = $groups[$key] ??= ['user_id' => $e['user_id'], 'market' => $e['market'], 'source' => $e['source'],
                'time_basis' => $e['time_basis'], 'finding' => $e['finding'], 'proposal' => $e['proposal'], 'legs' => 0,
                'inside_if_utc' => 0, 'inside_if_ist_wall' => 0, 'executions' => [], 'sample_stored' => []];
            $g['legs'] += $e['legs'];
            $g['inside_if_utc'] += $e['inside_if_utc'];
            $g['inside_if_ist_wall'] += $e['inside_if_ist_wall'];
            $g['executions'][] = $e['id'];
            if (count($g['sample_stored']) < 4) {
                $g['sample_stored'][] = "#{$e['id']} {$e['symbol']}: ".implode(', ', array_slice($e['stored'], 0, 3));
            }
            $groups[$key] = $g;
        }
        $rows = array_values($groups);

        $this->table(['user', 'market', 'source', 'trades', 'legs', 'in session if UTC', 'in session if IST wall', 'finding'],
            array_map(fn ($g) => [$g['user_id'], $g['market'], $g['source'], count($g['executions']), $g['legs'],
                $g['inside_if_utc'], $g['inside_if_ist_wall'], $g['finding']], $rows));
        foreach ($rows as $g) {
            $this->line("user {$g['user_id']} · {$g['market']} · {$g['source']} · {$g['finding']}: {$g['proposal']} (executions "
                .implode(', ', $g['executions']).')');
        }
        $this->info('Read-only: nothing was changed.');

        if ($path = $this->option('json')) {
            file_put_contents($path, json_encode(['generated_utc' => now('UTC')->toIso8601String(), 'groups' => $rows], JSON_PRETTY_PRINT));
            $this->info("Report written to {$path}");
        }

        return self::SUCCESS;
    }

    private function inside(string $market, string $hm): bool
    {
        [$from, $to] = self::SESSIONS[$market] ?? [null, null];

        return $from !== null && $hm >= $from && $hm <= $to;
    }

    /** @return array{0: string, 1: string} */
    private function judge(array $g): array
    {
        if ($g['time_basis'] === StrategyExecution::TIME_BASIS_UTC) {
            return ['verified UTC', 'none'];
        }
        if (! isset(self::SESSIONS[$g['market']])) {
            return ['no session hours to test (market '.$g['market'].')', 'review by hand'];
        }
        if ($g['source'] !== 'manual' && $g['shifted_placeholders'] === $g['legs']) {
            return ['session placeholders shifted +5h30m (converted twice)',
                'subtract 5h30m (back to the 09:15 / 15:30 IST placeholders), then treat them as placeholders; the real fill times are unknown'];
        }
        if ($g['source'] !== 'manual' && $g['placeholder_times'] === $g['legs']) {
            return ['session open / close placeholders (the import has no fill times)',
                'keep the times, mark them as placeholders; the real fill times are unknown'];
        }
        if ($g['inside_if_ist_wall'] > $g['inside_if_utc']) {
            return ['stored as IST wall-clock in a UTC column (likely)', 'subtract 5h30m from planned / opened / closed and every leg, then mark time_basis = utc'];
        }
        if ($g['inside_if_utc'] === $g['legs'] && $g['inside_if_ist_wall'] < $g['legs']) {
            return ['consistent with UTC', 'mark time_basis = utc'];
        }
        if ($g['inside_if_utc'] === $g['legs']) {
            return ['inside the session either way (ambiguous)', 'review by hand'];
        }

        return ['mixed / unclear', 'review by hand'];
    }
}
