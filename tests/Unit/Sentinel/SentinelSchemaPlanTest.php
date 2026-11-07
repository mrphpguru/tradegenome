<?php

namespace Tests\Unit\Sentinel;

use App\Console\Commands\DbPullCommand;
use RuntimeException;
use Tests\TestCase;

use function TradeGenome\SentinelDb\apply_plan;
use function TradeGenome\SentinelDb\ddl_files;
use function TradeGenome\SentinelDb\migration_plan;

use const TradeGenome\SentinelDb\LEDGER;

/**
 * The Sentinel schema tool's planning and execution rules (database/sentinel/sentinel_db.php), without a database:
 * --stop-after-one-file, dry-run/execute equivalence, db:pull exclusion of every Sentinel table, the unchanged default,
 * empty plans, blocked states and mid-file failures.
 */
class SentinelSchemaPlanTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('database/sentinel/sentinel_db.php');
    }

    private function states(array $map): array
    {
        return array_map(fn ($s) => ['state' => $s, 'present' => [], 'missing' => []], $map);
    }

    private function files(array $statementsPerFile): array
    {
        $out = [];
        foreach ($statementsPerFile as $name => $n) {
            $out[$name] = ['sha256' => hash('sha256', $name), 'statements' => array_map(fn ($i) => "$name#$i", range(1, $n))];
        }

        return $out;
    }

    /** Runs apply_plan with recording fakes; returns [result, executed statements, recorded files]. */
    private function run_plan(array $files, array $selected, ?string $failOn = null): array
    {
        $executed = $recorded = [];
        $result = apply_plan($files, $selected,
            function ($stmt) use (&$executed, $failOn) {
                if ($stmt === $failOn) {
                    throw new RuntimeException("boom at $stmt");
                }
                $executed[] = $stmt;
            },
            function ($name, $sha, $done) use (&$recorded) { $recorded[] = [$name, $done]; });

        return [$result, $executed, $recorded];
    }

    // 1 — at most one eligible file
    public function test_stop_after_one_file_selects_only_the_first_pending_file(): void
    {
        $states = $this->states(['0001_a.sql' => 'applied', '0002_b.sql' => 'pending', '0003_c.sql' => 'pending']);
        $plan = migration_plan($states, true);
        $this->assertSame([], $plan['blocked']);
        $this->assertSame(['0002_b.sql'], $plan['selected']);

        [$result, $executed, $recorded] = $this->run_plan($this->files(['0002_b.sql' => 1, '0003_c.sql' => 4]), $plan['selected']);
        $this->assertSame(['0002_b.sql'], $result['applied']);
        $this->assertSame(['0002_b.sql#1'], $executed);          // nothing of 0003 ran
        $this->assertSame([['0002_b.sql', 1]], $recorded);
    }

    public function test_stop_after_one_file_applies_every_statement_of_a_multi_statement_file_and_no_more(): void
    {
        $plan = migration_plan($this->states(['0017_t.sql' => 'pending', '0018_u.sql' => 'pending']), true);
        [$result, $executed] = $this->run_plan($this->files(['0017_t.sql' => 20, '0018_u.sql' => 2]), $plan['selected']);
        $this->assertCount(20, $executed);
        $this->assertSame(['0017_t.sql'], $result['applied']);
    }

    // 2 — dry-run reports exactly what execution would select
    public function test_dry_run_and_execution_share_one_plan(): void
    {
        $states = $this->states(['0001_a.sql' => 'applied', '0002_b.sql' => 'pending', '0003_c.sql' => 'pending']);
        foreach ([false, true] as $stop) {
            $dry = migration_plan($states, $stop)['selected'];          // what --dry-run prints
            [$result] = $this->run_plan($this->files(['0002_b.sql' => 1, '0003_c.sql' => 1]), migration_plan($states, $stop)['selected']);
            $this->assertSame($dry, $result['applied'], $stop ? 'with --stop-after-one-file' : 'default');
        }
    }

    // 3 — every table and the ledger the tool can create is excluded from db:pull
    public function test_every_sentinel_object_is_protected_from_db_pull(): void
    {
        $tables = [LEDGER];
        foreach (ddl_files() as $f) {
            $tables = array_merge($tables, $f['tables']);
        }
        $this->assertCount(28, $tables);                                // 27 tables (17 + 10 news) + the ledger
        foreach ($tables as $t) {
            $this->assertStringStartsWith('sentinel_', $t);
            $this->assertTrue(DbPullCommand::isProtected($t, config('dbpull')), "$t must be protected");
        }
    }

    // 4 — default behaviour unchanged: all pending files, in order
    public function test_default_selects_every_pending_file_in_order(): void
    {
        $states = $this->states(['0001_a.sql' => 'pending', '0002_b.sql' => 'applied', '0003_c.sql' => 'pending', '0004_d.sql' => 'pending']);
        $this->assertSame(['0001_a.sql', '0003_c.sql', '0004_d.sql'], migration_plan($states)['selected']);
    }

    // 5 — empty plans and failures
    public function test_nothing_pending_gives_an_empty_plan_and_executes_nothing(): void
    {
        $plan = migration_plan($this->states(['0001_a.sql' => 'applied', '0002_b.sql' => 'applied']), true);
        $this->assertSame([], $plan['selected']);
        [$result, $executed, $recorded] = $this->run_plan([], $plan['selected']);
        $this->assertSame([[], [], []], [$result['applied'], $executed, $recorded]);
        $this->assertNull($result['failed']);
        $this->assertSame([], migration_plan([], true)['selected']);    // no DDL files at all
    }

    public function test_blocked_states_select_nothing_even_with_stop_after_one_file(): void
    {
        foreach (['PARTIAL', 'checksum_mismatch', 'applied_but_objects_missing'] as $bad) {
            foreach ([false, true] as $stop) {
                $plan = migration_plan($this->states(['0001_a.sql' => 'pending', '0002_b.sql' => $bad, '0003_c.sql' => 'pending']), $stop);
                $this->assertSame([], $plan['selected'], "$bad stop=".var_export($stop, true));
                $this->assertSame(["0002_b.sql: $bad"], $plan['blocked']);
            }
        }
    }

    public function test_a_failure_mid_file_stops_everything_and_records_nothing_for_that_file(): void
    {
        $files = $this->files(['0001_a.sql' => 1, '0002_b.sql' => 3, '0003_c.sql' => 1]);
        [$result, $executed, $recorded] = $this->run_plan($files, ['0001_a.sql', '0002_b.sql', '0003_c.sql'], '0002_b.sql#2');
        $this->assertSame(['0001_a.sql'], $result['applied']);
        $this->assertSame(['file' => '0002_b.sql', 'statement' => 2, 'of' => 3, 'error' => 'boom at 0002_b.sql#2'], $result['failed']);
        $this->assertSame(['0001_a.sql#1', '0002_b.sql#1'], $executed);  // 0003 never ran
        $this->assertSame([['0001_a.sql', 1]], $recorded);               // 0002 not recorded → status PARTIAL
    }

    public function test_the_real_ddl_files_parse_into_the_expected_plan(): void
    {
        $files = ddl_files();
        $this->assertCount(31, $files);
        $this->assertSame('0001_sentinel_fetches.sql', array_key_first($files));
        $this->assertCount(20, $files['0017_sentinel_append_only_triggers.sql']['statements']);
        $this->assertSame(['sentinel_fetches'], $files['0001_sentinel_fetches.sql']['tables']);
        $this->assertCount(18, $files['0029_sentinel_news_append_only_triggers.sql']['statements']);
        $this->assertSame(['sentinel_news_alerts'], $files['0025_sentinel_news_alerts.sql']['tables']);
        $this->assertCount(2, $files['0031_sentinel_news_excursions_append_only_triggers.sql']['statements']);
        $pending = array_map(fn () => ['state' => 'pending', 'present' => [], 'missing' => []], $files);
        $this->assertSame(['0001_sentinel_fetches.sql'], migration_plan($pending, true)['selected']);
    }

    public function test_0018_only_widens_the_regime_atr_column(): void
    {
        $f = ddl_files()['0018_sentinel_regime_labels_atr_precision.sql'];
        $this->assertSame(['ALTER TABLE sentinel_regime_labels MODIFY COLUMN atr DECIMAL(40,28) NULL'], $f['statements']);
        $this->assertSame([], $f['tables']);
        $this->assertSame([], $f['triggers']);
    }
}
