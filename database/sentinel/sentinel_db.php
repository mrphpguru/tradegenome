<?php
/**
 * TradeGenome Sentinel — admin-run schema, grants, verification and backup tool (PHP CLI + PDO, no framework).
 *
 * Run locally by the owner, with an admin MySQL account. Never run by the Python or Laravel runtime.
 *
 *   php database/sentinel/sentinel_db.php <command> --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
 *   Admin password: env SENTINEL_ADMIN_PASSWORD (never a command-line argument).
 *
 * Commands
 *   status        applied / pending / checksum-mismatch / PARTIAL per DDL file
 *   migrate       apply pending DDL files in order; stops on the first failure; never drops anything
 *                 --stop-after-one-file  apply at most ONE pending file (the first in order), then stop
 *                 --dry-run              print exactly the files `migrate` would apply (same flags), execute nothing
 *   resume        --file=NAME  forward-complete ONE partially applied file (existing objects must match; nothing dropped)
 *   check         every applied file's tables and triggers exist and its checksum is unchanged; pending files are
 *                 reported (exit 0) unless --require-complete is given
 *   grant         create runtime users if missing (env SENTINEL_WRITER_PASSWORD / _READER_ / _BACKUP_) and apply
 *                 table-level grants on every existing sentinel_* table (idempotent)
 *   verify        executable positive/negative permission and immutability tests; all writes inside transactions
 *                 that are rolled back (no rows remain; auto-increment counters may advance)
 *   backup        --out=DIR   data-only dump of the explicitly enumerated sentinel tables + manifest (counts, checksums)
 *   restore-test  --dump=FILE --manifest=FILE   restore into a fresh <db>_restore_test_<stamp> database, compare,
 *                 confirm triggers, then drop that test database (only that one)
 */

namespace TradeGenome\SentinelDb;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

const DDL_DIR = __DIR__.'/ddl';
const LEDGER = 'sentinel_schema_migrations';
const RUNTIME = [
    'writer' => 'sentinel_writer',
    'reader' => 'sentinel_reader',
    'backup' => 'sentinel_backup',
];
// Tables the writer may UPDATE (a research run is opened, then finished once). Everything else: INSERT only.
const WRITER_UPDATABLE = ['sentinel_research_runs'];
const APPEND_ONLY = ['sentinel_fetches', 'sentinel_raw_candles', 'sentinel_candle_observations',
    'sentinel_orderbook_samples', 'sentinel_datasets', 'sentinel_quality_runs', 'sentinel_quality_findings',
    'sentinel_fact_events', 'sentinel_shadow_observations', 'sentinel_reviews',
    'sentinel_news_fetches', 'sentinel_news_events', 'sentinel_news_event_versions', 'sentinel_news_verifications',
    'sentinel_news_overrides', 'sentinel_news_alerts', 'sentinel_news_shocks', 'sentinel_news_reactions',
    'sentinel_news_actuals', 'sentinel_news_excursions'];

function opts(array $argv): array
{
    $o = ['host' => '127.0.0.1', 'port' => '3306', 'database' => 'tradegenome', 'user' => 'root'];
    foreach (array_slice($argv, 2) as $a) {
        if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
            $o[$m[1]] = $m[2];
        } elseif (preg_match('/^--([a-z-]+)$/', $a, $m)) {
            $o[$m[1]] = true;
        }
    }
    $o['command'] = $argv[1] ?? 'help';

    return $o;
}

function pdo(array $o, string $user, string $password, ?string $db = null): PDO
{
    $dsn = "mysql:host={$o['host']};port={$o['port']};charset=utf8mb4".($db === null ? ";dbname={$o['database']}" : ($db === '' ? '' : ";dbname=$db"));
    return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

function admin(array $o, ?string $db = null): PDO
{
    return pdo($o, $o['user'], (string) getenv('SENTINEL_ADMIN_PASSWORD'), $db);
}

/** @return array<string, array{path:string, sha256:string, statements:list<string>, tables:list<string>, triggers:list<string>}> */
function ddl_files(): array
{
    $out = [];
    foreach (glob(DDL_DIR.'/[0-9][0-9][0-9][0-9]_*.sql') as $path) {
        $sql = file_get_contents($path);
        $stmts = array_values(array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $sql))), 'strlen'));
        $stmts = array_map(fn ($s) => rtrim($s, ";\n "), $stmts);
        preg_match_all('/CREATE TABLE\s+`?(sentinel_[a-z0-9_]+)`?/i', $sql, $t);
        preg_match_all('/CREATE TRIGGER\s+`?(sentinel_[a-z0-9_]+)`?/i', $sql, $g);
        $out[basename($path)] = ['path' => $path, 'sha256' => hash('sha256', $sql), 'statements' => $stmts,
            'tables' => array_map('strtolower', $t[1]), 'triggers' => array_map('strtolower', $g[1])];
    }
    ksort($out);

    return $out;
}

function existing(PDO $db): array
{
    $tables = array_map('strtolower', $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'sentinel\\_%'")->fetchAll(PDO::FETCH_COLUMN));
    $triggers = array_map('strtolower', $db->query("SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name LIKE 'sentinel\\_%'")->fetchAll(PDO::FETCH_COLUMN));

    return [$tables, $triggers];
}

function ledger(PDO $db): array
{
    $db->exec('CREATE TABLE IF NOT EXISTS '.LEDGER.' (file VARCHAR(128) NOT NULL PRIMARY KEY, sha256 CHAR(64) NOT NULL, statements INT NOT NULL, applied_by VARCHAR(128) NOT NULL, applied_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    return $db->query('SELECT file, sha256 FROM '.LEDGER)->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** applied | pending | checksum_mismatch | partial (some of its objects exist but the file is not recorded) */
function states(PDO $db): array
{
    $applied = ledger($db);
    [$tables, $triggers] = existing($db);
    $out = [];
    foreach (ddl_files() as $name => $f) {
        $present = array_values(array_intersect(array_merge($f['tables'], $f['triggers']), array_merge($tables, $triggers)));
        $missing = array_values(array_diff(array_merge($f['tables'], $f['triggers']), array_merge($tables, $triggers)));
        if (isset($applied[$name])) {
            $state = $applied[$name] !== $f['sha256'] ? 'checksum_mismatch' : ($missing ? 'applied_but_objects_missing' : 'applied');
        } else {
            $state = $present ? 'PARTIAL' : 'pending';
        }
        $out[$name] = ['state' => $state, 'present' => $present, 'missing' => $missing];
    }

    return $out;
}

function cmd_status(array $o): int
{
    $bad = 0;
    foreach (states(admin($o)) as $name => $s) {
        printf("%-44s %-28s%s\n", $name, $s['state'], $s['state'] === 'PARTIAL' ? '  present: '.implode(', ', $s['present']) : '');
        $bad += in_array($s['state'], ['PARTIAL', 'checksum_mismatch', 'applied_but_objects_missing'], true);
    }

    return $bad ? 2 : 0;
}

/**
 * The single planning rule shared by `migrate` and `migrate --dry-run`.
 * Any file in a blocked state (PARTIAL, checksum_mismatch, applied_but_objects_missing) blocks the whole plan.
 * Otherwise the pending files are selected in file order; with $stopAfterOne, only the first one.
 *
 * @param  array<string, array{state:string}>  $states  ordered by file name
 * @return array{blocked: list<string>, selected: list<string>}
 */
function migration_plan(array $states, bool $stopAfterOne = false): array
{
    $blocked = [];
    foreach ($states as $name => $s) {
        if ($s['state'] !== 'pending' && $s['state'] !== 'applied') {
            $blocked[] = "$name: {$s['state']}";
        }
    }
    if ($blocked) {
        return ['blocked' => $blocked, 'selected' => []];
    }
    $selected = [];
    foreach ($states as $name => $s) {
        if ($s['state'] === 'pending') {
            $selected[] = $name;
            if ($stopAfterOne) {
                break;
            }
        }
    }

    return ['blocked' => [], 'selected' => $selected];
}

/**
 * Execute the selected files in order. A file is recorded only after all of its statements succeed; the first
 * failure stops everything (later files are not touched) and nothing is ever dropped.
 *
 * @return array{applied: list<string>, failed: ?array{file:string, statement:int, of:int, error:string}}
 */
function apply_plan(array $files, array $selected, callable $exec, callable $record): array
{
    $applied = [];
    foreach ($selected as $name) {
        $statements = $files[$name]['statements'];
        $done = 0;
        foreach ($statements as $stmt) {
            try {
                $exec($stmt);
                $done++;
            } catch (Throwable $e) {
                return ['applied' => $applied, 'failed' => ['file' => $name, 'statement' => $done + 1,
                    'of' => count($statements), 'error' => $e->getMessage()]];
            }
        }
        $record($name, $files[$name]['sha256'], $done);
        $applied[] = $name;
    }

    return ['applied' => $applied, 'failed' => null];
}

function cmd_migrate(array $o): int
{
    $db = admin($o);
    $stopAfterOne = ! empty($o['stop-after-one-file']);
    $plan = migration_plan(states($db), $stopAfterOne);
    if ($plan['blocked']) {
        fwrite(STDERR, 'STOP: '.implode('; ', $plan['blocked'])." — resolve first (03_STORAGE_PROPOSAL.md §5).
");

        return 2;
    }
    $mode = $stopAfterOne ? ' (--stop-after-one-file)' : '';
    if (! empty($o['dry-run'])) {
        echo $plan['selected'] ? "dry-run$mode: would apply ".implode(', ', $plan['selected'])."
" : "dry-run$mode: nothing to apply
";
        echo "dry-run: nothing executed
";

        return 0;
    }
    if (! $plan['selected']) {
        echo "migrate$mode: nothing to apply
";

        return cmd_check($o);
    }
    $user = $db->query('SELECT CURRENT_USER()')->fetchColumn();
    $result = apply_plan(ddl_files(), $plan['selected'], fn ($stmt) => $db->exec($stmt),
        function ($name, $sha, $done) use ($db, $user) {
            $st = $db->prepare('INSERT INTO '.LEDGER.' (file, sha256, statements, applied_by) VALUES (?, ?, ?, ?)');
            $st->execute([$name, $sha, $done, $user]);
            echo "applied $name ($done statements)
";
        });
    if ($result['failed']) {
        $f = $result['failed'];
        fwrite(STDERR, "FAILED {$f['file']} at statement {$f['statement']}/{$f['of']}: {$f['error']}
");
        fwrite(STDERR, "Nothing was dropped. Run `status` — the file is PARTIAL if any of its statements succeeded.
");

        return 2;
    }

    return cmd_check($o);
}

/** The object a single DDL statement creates: ['table'|'trigger', name], or null. */
function statement_object(string $stmt): ?array
{
    if (preg_match('/^CREATE TABLE\s+`?(sentinel_[a-z0-9_]+)`?/i', $stmt, $m)) {
        return ['table', strtolower($m[1])];
    }
    if (preg_match('/^CREATE TRIGGER\s+`?(sentinel_[a-z0-9_]+)`?/i', $stmt, $m)) {
        return ['trigger', strtolower($m[1])];
    }

    return null;
}

/** Does an existing object match its statement? Tables: same column names in order. Triggers: same action text. */
function object_matches(PDO $db, string $kind, string $name, string $stmt): bool
{
    if ($kind === 'table') {
        $cols = $db->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '$name' ORDER BY ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
        preg_match_all('/^\s{2}([a-z_][a-z0-9_]*)\s+(?!KEY|CONSTRAINT)[A-Z]/m', $stmt, $m);
        $expected = array_values(array_filter($m[1], fn ($c) => ! in_array(strtoupper($c), ['UNIQUE', 'KEY', 'CONSTRAINT', 'PRIMARY'], true)));

        return array_map('strtolower', $cols) === $expected;
    }
    $action = $db->query("SELECT action_statement FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = '$name'")->fetchColumn();

    return $action !== false && str_contains($stmt, trim((string) $action));
}

/**
 * Forward-complete ONE partially applied file (explicit --file=NAME). Existing objects must match their statements;
 * only the missing ones are created; then the file is recorded. Never drops or alters an existing object.
 */
function cmd_resume(array $o): int
{
    $name = $o['file'] ?? '';
    $db = admin($o);
    $s = states($db)[$name] ?? null;
    if ($s === null || $s['state'] !== 'PARTIAL') {
        fwrite(STDERR, "resume: $name is ".($s['state'] ?? 'unknown')." — only a PARTIAL file can be resumed\n");

        return 2;
    }
    $f = ddl_files()[$name];
    [$tables, $triggers] = existing($db);
    $todo = [];
    foreach ($f['statements'] as $stmt) {
        $obj = statement_object($stmt);
        if ($obj === null) {
            fwrite(STDERR, "resume: statement without a recognised object; resolve manually\n");

            return 2;
        }
        [$kind, $obj_name] = $obj;
        $exists = in_array($obj_name, $kind === 'table' ? $tables : $triggers, true);
        if ($exists && ! object_matches($db, $kind, $obj_name, $stmt)) {
            fwrite(STDERR, "resume: existing $kind $obj_name differs from its DDL — STOP, manual review required (nothing changed)\n");

            return 2;
        }
        if (! $exists) {
            $todo[] = $stmt;
        }
    }
    foreach ($todo as $stmt) {
        $db->exec($stmt);
    }
    $st = $db->prepare('INSERT INTO '.LEDGER.' (file, sha256, statements, applied_by) VALUES (?, ?, ?, ?)');
    $st->execute([$name, $f['sha256'], count($f['statements']), $db->query('SELECT CURRENT_USER()')->fetchColumn().' (resumed)']);
    echo "resumed $name: created ".count($todo).' missing object(s), kept '.(count($f['statements']) - count($todo))." existing\n";

    return cmd_check($o);
}

function cmd_check(array $o): int
{
    $bad = $pending = 0;
    foreach (states(admin($o)) as $name => $s) {
        if ($s['state'] === 'pending') {
            $pending++;
        } elseif ($s['state'] !== 'applied') {
            echo "NOT OK  $name: {$s['state']}".($s['missing'] ? ' missing='.implode(',', $s['missing']) : '')."
";
            $bad++;
        }
    }
    if ($pending && ! empty($o['require-complete'])) {
        echo "NOT OK  $pending file(s) still pending (--require-complete)
";
        $bad++;
    }
    echo $bad ? "check: $bad problem(s)
" : ($pending ? "check: applied files intact; $pending pending
" : "check: all DDL files applied and intact
");

    return $bad ? 2 : 0;
}

function sentinel_tables(PDO $db): array
{
    return existing($db)[0];
}

function cmd_grant(array $o): int
{
    $db = admin($o);
    $schema = $o['database'];
    foreach (RUNTIME as $role => $user) {
        $pw = getenv('SENTINEL_'.strtoupper($role).'_PASSWORD');
        if ($pw === false || $pw === '') {
            fwrite(STDERR, "env SENTINEL_".strtoupper($role)."_PASSWORD is not set\n");

            return 2;
        }
        $st = $db->prepare("CREATE USER IF NOT EXISTS ?@'localhost' IDENTIFIED BY ?");
        $st->execute([$user, $pw]);
    }
    $count = 0;
    foreach (sentinel_tables($db) as $t) {
        $q = "`$schema`.`$t`";
        $writer = in_array($t, WRITER_UPDATABLE, true) ? 'SELECT, INSERT, UPDATE' : 'SELECT, INSERT';
        if ($t === LEDGER) {
            $writer = 'SELECT';
        }
        $db->exec("GRANT $writer ON $q TO 'sentinel_writer'@'localhost'");
        $db->exec("GRANT SELECT ON $q TO 'sentinel_reader'@'localhost'");
        $db->exec("GRANT SELECT ON $q TO 'sentinel_backup'@'localhost'");
        $count++;
    }
    echo "grants applied on $count sentinel tables\n";

    return 0;
}

// ---- verification -------------------------------------------------------------------------------------------------

final class Probe
{
    public int $pass = 0;
    public int $fail = 0;

    public function expect(string $who, string $what, bool $shouldWork, callable $fn, string|array|null $mustContain = null): void
    {
        try {
            $fn();
            $ok = $shouldWork;
            $msg = 'succeeded';
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            $ok = ! $shouldWork && ($mustContain === null || (bool) array_filter((array) $mustContain, fn ($m) => str_contains($msg, $m)));
        }
        $this->{$ok ? 'pass' : 'fail'}++;
        printf("%s  %-8s %-62s expected %-7s → %s\n", $ok ? 'PASS' : 'FAIL', $who, $what, $shouldWork ? 'ALLOW' : 'DENY', substr(preg_replace('/\s+/', ' ', $msg), 0, 110));
    }
}

function in_tx(PDO $db, callable $fn): void
{
    $db->beginTransaction();
    try {
        $fn($db);
    } finally {
        $db->rollBack();
    }
}

function seed_rows(PDO $db): array
{
    // Minimal rows inside the caller's transaction (rolled back afterwards).
    $db->exec("INSERT INTO sentinel_fetches (source, endpoint, pair, resolution, req_from_ms, req_to_ms, fetched_at_ms, client_version, response_sha256) VALUES ('verify','verify','B-XAU_USDT','1',0,0,0,'verify',REPEAT('a',64))");
    $f = (int) $db->lastInsertId();
    $db->exec("INSERT INTO sentinel_raw_candles (pair, resolution, open_ms, open, high, low, close, volume, content_sha256, first_fetch_id) VALUES ('VERIFY','1',0,1,2,0.5,1.5,1,REPEAT('b',64),$f)");
    $c = (int) $db->lastInsertId();
    $db->exec("INSERT INTO sentinel_candle_observations (raw_candle_id, fetch_id, kind, open, high, low, close, volume, content_sha256) VALUES ($c,$f,'conflict',1,2,0.5,1.4,1,REPEAT('c',64))");
    $db->exec("INSERT INTO sentinel_shadow_observations (assessed_at_ms, data_as_of_ms, freshness_ms, quality, decision, payload, payload_sha256) VALUES (0,0,0,'valid','WAIT','{}',REPEAT('d',64))");

    return ['fetch' => $f, 'candle' => $c];
}

const IMMUTABLE_CASES = ['sentinel_raw_candles' => "close = close + 1", 'sentinel_candle_observations' => "kind = 'x'",
    'sentinel_fetches' => "error = 'x'", 'sentinel_shadow_observations' => "decision = 'x'"];

function cmd_verify(array $o): int
{
    $p = new Probe();
    $schema = $o['database'];
    $schema_name = strtolower($schema);
    $pw = fn ($r) => (string) getenv('SENTINEL_'.strtoupper($r).'_PASSWORD');
    $writer = pdo($o, 'sentinel_writer', $pw('writer'));
    $reader = pdo($o, 'sentinel_reader', $pw('reader'));
    $backup = pdo($o, 'sentinel_backup', $pw('backup'));
    $adm = admin($o);

    // Writer: INSERT allowed everywhere it should be; no UPDATE/DELETE on append-only data; no DDL; no app tables.
    $p->expect('writer', 'INSERT fetch + raw candle + observation + shadow (rolled back)', true, fn () => in_tx($writer, fn ($d) => seed_rows($d)));
    foreach (IMMUTABLE_CASES as $t => $set) {
        $p->expect('writer', "UPDATE $t", false, fn () => in_tx($writer, function ($d) use ($t, $set) { seed_rows($d); $d->exec("UPDATE $t SET $set"); }), 'command denied');
        $p->expect('writer', "DELETE FROM $t", false, fn () => in_tx($writer, function ($d) use ($t) { seed_rows($d); $d->exec("DELETE FROM $t"); }), 'command denied');
    }
    $p->expect('writer', 'INSERT ... ON DUPLICATE KEY UPDATE raw candle', false, fn () => in_tx($writer, function ($d) {
        $ids = seed_rows($d);
        $d->exec("INSERT INTO sentinel_raw_candles (pair, resolution, open_ms, open, high, low, close, volume, content_sha256, first_fetch_id) VALUES ('VERIFY','1',0,1,2,0.5,1.5,1,REPEAT('b',64),{$ids['fetch']}) ON DUPLICATE KEY UPDATE close = 9");
    }), 'command denied');
    $p->expect('writer', 'REPLACE INTO raw candle', false, fn () => in_tx($writer, function ($d) {
        $ids = seed_rows($d);
        $d->exec("REPLACE INTO sentinel_raw_candles (pair, resolution, open_ms, open, high, low, close, volume, content_sha256, first_fetch_id) VALUES ('VERIFY','1',0,1,2,0.5,1.5,1,REPEAT('b',64),{$ids['fetch']})");
    }), 'command denied');
    $p->expect('writer', 'INSERT IGNORE duplicate raw candle (idempotent no-op)', true, fn () => in_tx($writer, function ($d) {
        $ids = seed_rows($d);
        $d->exec("INSERT IGNORE INTO sentinel_raw_candles (pair, resolution, open_ms, open, high, low, close, volume, content_sha256, first_fetch_id) VALUES ('VERIFY','1',0,1,2,0.5,1.5,1,REPEAT('b',64),{$ids['fetch']})");
        if ((int) $d->query("SELECT COUNT(*) FROM sentinel_raw_candles WHERE pair='VERIFY'")->fetchColumn() !== 1) { throw new RuntimeException('duplicate inserted'); }
    }));
    $p->expect('writer', 'UPDATE sentinel_research_runs (allowed status update)', true, fn () => in_tx($writer, function ($d) {
        $d->exec("INSERT INTO sentinel_datasets (dataset_key, definition, history_start_ms, params, raw_max_id, content_sha256) VALUES ('verify','verify',0,'{}',0,REPEAT('e',64))");
        $ds = (int) $d->lastInsertId();
        $d->exec("INSERT INTO sentinel_research_runs (plan_hash, dataset_id, period, params, code_version, status) VALUES ('verifyverifyveri',$ds,'dev','{}','verify','running')");
        $d->exec("UPDATE sentinel_research_runs SET status='finished' WHERE plan_hash='verifyverifyveri'");
    }));
    $p->expect('writer', 'TRUNCATE sentinel_raw_candles', false, fn () => $writer->exec('TRUNCATE TABLE sentinel_raw_candles'), 'denied');
    $p->expect('writer', 'DROP TABLE sentinel_raw_candles', false, fn () => $writer->exec('DROP TABLE sentinel_raw_candles'), 'denied');
    $p->expect('writer', 'CREATE TABLE sentinel_new', false, fn () => $writer->exec('CREATE TABLE sentinel_new (id INT)'), 'denied');
    $p->expect('writer', 'ALTER TABLE sentinel_raw_candles', false, fn () => $writer->exec('ALTER TABLE sentinel_raw_candles ADD COLUMN z INT'), 'denied');
    $p->expect('writer', 'DROP TRIGGER sentinel_raw_candles_no_update', false, fn () => $writer->exec('DROP TRIGGER sentinel_raw_candles_no_update'), 'denied');
    $p->expect('writer', 'SELECT an application table (migrations)', false, fn () => $writer->query('SELECT * FROM migrations LIMIT 1')->fetchAll(), 'denied');
    $p->expect('writer', 'UPDATE schema ledger', false, fn () => $writer->exec('UPDATE '.LEDGER." SET sha256 = sha256"), 'denied');

    $p->expect('writer', 'CREATE TRIGGER on a sentinel table', false, fn () => $writer->exec("CREATE TRIGGER sentinel_x BEFORE INSERT ON sentinel_reviews FOR EACH ROW SET @x = 1"), ['denied', '1419']);

    // Reader (Laravel) and backup: SELECT only, on every sentinel table; nothing else.
    $families = ['raw candles' => 'sentinel_raw_candles', 'observations' => 'sentinel_candle_observations',
        'fetches' => 'sentinel_fetches', 'facts' => 'sentinel_facts', 'fact events' => 'sentinel_fact_events',
        'research runs' => 'sentinel_research_runs', 'sim trades' => 'sentinel_sim_trades',
        'shadow observations' => 'sentinel_shadow_observations', 'reviews' => 'sentinel_reviews',
        'schema ledger' => LEDGER];
    foreach (['reader' => $reader, 'backup' => $backup] as $who => $conn) {
        foreach ($families as $label => $t) {
            $p->expect($who, "SELECT $label", true, fn () => $conn->query("SELECT COUNT(*) FROM $t")->fetchColumn());
        }
        $p->expect($who, 'INSERT (fetch + candle)', false, fn () => in_tx($conn, fn ($d) => seed_rows($d)), 'denied');
        $p->expect($who, 'UPDATE sentinel_research_runs', false, fn () => $conn->exec('UPDATE sentinel_research_runs SET status = status'), 'denied');
        $p->expect($who, 'DELETE FROM sentinel_reviews', false, fn () => $conn->exec('DELETE FROM sentinel_reviews'), 'denied');
        $p->expect($who, 'TRUNCATE sentinel_shadow_observations', false, fn () => $conn->exec('TRUNCATE TABLE sentinel_shadow_observations'), 'denied');
        $p->expect($who, 'DROP TABLE sentinel_reviews', false, fn () => $conn->exec('DROP TABLE sentinel_reviews'), 'denied');
        $p->expect($who, 'ALTER TABLE sentinel_facts', false, fn () => $conn->exec('ALTER TABLE sentinel_facts ADD COLUMN z INT'), 'denied');
        $p->expect($who, 'CREATE TABLE sentinel_new', false, fn () => $conn->exec('CREATE TABLE sentinel_new (id INT)'), 'denied');
        $p->expect($who, 'CREATE TRIGGER', false, fn () => $conn->exec("CREATE TRIGGER sentinel_y BEFORE INSERT ON sentinel_reviews FOR EACH ROW SET @y = 1"), ['denied', '1419']);
        $p->expect($who, 'DROP TRIGGER sentinel_raw_candles_no_delete', false, fn () => $conn->exec('DROP TRIGGER sentinel_raw_candles_no_delete'), 'denied');
        $p->expect($who, 'SELECT an application table (migrations)', false, fn () => $conn->query('SELECT * FROM migrations LIMIT 1')->fetchAll(), 'denied');
    }
    $p->expect('writer', 'SELECT reviews and research runs (needed for idempotent writes)', true, fn () => $writer->query('SELECT (SELECT COUNT(*) FROM sentinel_reviews) + (SELECT COUNT(*) FROM sentinel_research_runs)')->fetchColumn());

    // Admin (migration identity): triggers stop even an all-privileged account from UPDATE/DELETE.
    foreach (IMMUTABLE_CASES as $t => $set) {
        $p->expect('admin', "UPDATE $t (trigger)", false, fn () => in_tx($adm, function ($d) use ($t, $set) { seed_rows($d); $d->exec("UPDATE $t SET $set"); }), 'append-only');
        $p->expect('admin', "DELETE FROM $t (trigger)", false, fn () => in_tx($adm, function ($d) use ($t) { seed_rows($d); $d->exec("DELETE FROM $t WHERE 1=1"); }), 'append-only');
    }
    $p->expect('admin', 'migration identity can read the schema ledger', true, fn () => $adm->query('SELECT COUNT(*) FROM '.LEDGER)->fetchColumn());

    // Privilege inventory (exact scope; independent of server settings such as binary logging).
    $tables = sentinel_tables($adm);
    $allowed = ['sentinel_writer' => fn ($t) => $t === LEDGER ? ['SELECT'] : (in_array($t, WRITER_UPDATABLE, true) ? ['INSERT', 'SELECT', 'UPDATE'] : ['INSERT', 'SELECT']),
        'sentinel_reader' => fn ($t) => ['SELECT'], 'sentinel_backup' => fn ($t) => ['SELECT']];
    foreach ($allowed as $user => $rule) {
        $global = $adm->query("SELECT privilege_type FROM information_schema.user_privileges WHERE grantee = \"'$user'@'localhost'\"")->fetchAll(PDO::FETCH_COLUMN);
        $p->expect('admin', "$user: no global privilege beyond USAGE", true, function () use ($global) { if (array_diff($global, ['USAGE'])) { throw new RuntimeException('global: '.implode(',', $global)); } });
        $schema = $adm->query("SELECT COUNT(*) FROM information_schema.schema_privileges WHERE grantee = \"'$user'@'localhost'\"")->fetchColumn();
        $cols = $adm->query("SELECT COUNT(*) FROM information_schema.column_privileges WHERE grantee = \"'$user'@'localhost'\"")->fetchColumn();
        $p->expect('admin', "$user: no database-wide or column privileges", true, function () use ($schema, $cols) { if ($schema + $cols) { throw new RuntimeException("schema=$schema column=$cols"); } });
        $rows = $adm->query("SELECT table_schema, table_name, privilege_type FROM information_schema.table_privileges WHERE grantee = \"'$user'@'localhost'\"")->fetchAll();
        $got = [];
        foreach ($rows as $r) {
            $got[strtolower($r['TABLE_SCHEMA'] ?? $r['table_schema']).'.'.strtolower($r['TABLE_NAME'] ?? $r['table_name'])][] = $r['PRIVILEGE_TYPE'] ?? $r['privilege_type'];
        }
        $p->expect('admin', "$user: table privileges exactly as the matrix, on sentinel tables only", true, function () use ($got, $tables, $rule, $schema_name) {
            $want = [];
            foreach ($tables as $t) { $want["$schema_name.$t"] = $rule($t); }
            foreach ($got as &$v) { sort($v); }
            ksort($got); ksort($want);
            if ($got !== $want) { throw new RuntimeException('differs: '.json_encode(array_diff_assoc(array_map('json_encode', $got), array_map('json_encode', $want)))); }
        });
    }

    // No verification row may remain.
    $left = (int) $adm->query("SELECT (SELECT COUNT(*) FROM sentinel_raw_candles WHERE pair='VERIFY') + (SELECT COUNT(*) FROM sentinel_fetches WHERE source='verify') + (SELECT COUNT(*) FROM sentinel_datasets WHERE dataset_key='verify')")->fetchColumn();
    $p->expect('admin', 'no verification rows remain after rollback', true, function () use ($left) { if ($left !== 0) { throw new RuntimeException("$left rows remain"); } });

    echo "verify: {$p->pass} passed, {$p->fail} failed\n";

    return $p->fail ? 2 : 0;
}

// ---- backup / restore test ----------------------------------------------------------------------------------------

function defaults_file(array $o, string $user, string $password): string
{
    $f = tempnam(sys_get_temp_dir(), 'snt');
    file_put_contents($f, "[client]\nuser=$user\npassword=\"".addcslashes($password, '"\\')."\"\nhost={$o['host']}\nport={$o['port']}\n");

    return $f;
}

function mysql_bin(array $o, string $name): string
{
    return $o['mysql-bin'] ?? ('E:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/'.$name.'.exe');
}

function table_stats(PDO $db, array $tables): array
{
    $out = [];
    foreach ($tables as $t) {
        $rows = (int) $db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
        $sum = $db->query("CHECKSUM TABLE `$t` EXTENDED")->fetch()['Checksum'];
        $out[$t] = ['rows' => $rows, 'checksum' => (string) $sum];
    }
    ksort($out);

    return $out;
}

function cmd_backup(array $o): int
{
    $out = rtrim($o['out'] ?? '', '/\\');
    if ($out === '') {
        fwrite(STDERR, "--out=DIR required\n");

        return 2;
    }
    @mkdir($out, 0700, true);
    $db = pdo($o, 'sentinel_backup', (string) getenv('SENTINEL_BACKUP_PASSWORD'));
    // Explicit enumeration: every base table named sentinel_% (underscore escaped), except the schema ledger.
    $tables = $db->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE 'sentinel\\_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    $expected = [];
    foreach (ddl_files() as $f) {
        $expected = array_merge($expected, $f['tables']);
    }
    $missing = array_diff($expected, array_map('strtolower', $tables));
    if ($missing) {
        fwrite(STDERR, 'STOP: tables expected from DDL but not visible to the backup user: '.implode(', ', $missing)."\n");

        return 2;
    }
    $stamp = gmdate('Ymd\THis\Z');
    $dump = "$out/sentinel_data_$stamp.sql";
    $cnf = defaults_file($o, 'sentinel_backup', (string) getenv('SENTINEL_BACKUP_PASSWORD'));
    $stats = table_stats($db, $tables);   // taken just before the dump; the dump is one consistent snapshot
    $cmd = array_merge([mysql_bin($o, 'mysqldump'), "--defaults-extra-file=$cnf", '--single-transaction', '--no-tablespaces',
        '--no-create-info', '--skip-triggers', '--hex-blob', '--complete-insert', '--order-by-primary',
        '--set-gtid-purged=OFF', "--result-file=$dump", $o['database']], $tables);
    exec(implode(' ', array_map('escapeshellarg', $cmd)).' 2>&1', $lines, $code);
    unlink($cnf);
    if ($code !== 0) {
        fwrite(STDERR, "mysqldump failed ($code): ".implode("\n", $lines)."\n");

        return 2;
    }
    $manifest = ['created_utc' => $stamp, 'database' => $o['database'], 'tables' => $stats, 'dump' => basename($dump),
        'dump_sha256' => hash_file('sha256', $dump), 'ddl' => array_map(fn ($f) => $f['sha256'], ddl_files())];
    file_put_contents("$out/sentinel_data_$stamp.manifest.json", json_encode($manifest, JSON_PRETTY_PRINT));
    echo 'backup: '.count($tables)." tables → $dump\n";

    return 0;
}

function cmd_restore_test(array $o): int
{
    $manifest = json_decode(file_get_contents($o['manifest']), true);
    if (hash_file('sha256', $o['dump']) !== $manifest['dump_sha256']) {
        fwrite(STDERR, "STOP: dump sha256 does not match its manifest\n");

        return 2;
    }
    $test = $o['database'].'_restore_test_'.gmdate('YmdHis');
    $root = admin($o, '');
    $root->exec("CREATE DATABASE `$test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $t = pdo($o, $o['user'], (string) getenv('SENTINEL_ADMIN_PASSWORD'), $test);
        foreach (ddl_files() as $f) {
            foreach ($f['statements'] as $s) {
                $t->exec($s);
            }
        }
        ledger($t);   // the backup also carries the schema ledger's rows
        $cnf = defaults_file($o, $o['user'], (string) getenv('SENTINEL_ADMIN_PASSWORD'));
        $cmd = implode(' ', array_map('escapeshellarg', [mysql_bin($o, 'mysql'), "--defaults-extra-file=$cnf", $test])).' < '.escapeshellarg($o['dump']).' 2>&1';
        exec($cmd, $lines, $code);
        unlink($cnf);
        if ($code !== 0) {
            fwrite(STDERR, "restore failed: ".implode("\n", $lines)."\n");

            return 2;
        }
        $got = table_stats($t, array_keys($manifest['tables']));
        $bad = 0;
        foreach ($manifest['tables'] as $table => $want) {
            $ok = $got[$table] == $want;
            $bad += ! $ok;
            printf("%s  %-36s rows %8d / %8d   checksum %s\n", $ok ? 'MATCH' : 'DIFF ', $table, $got[$table]['rows'], $want['rows'], $ok ? 'equal' : "{$got[$table]['checksum']} vs {$want['checksum']}");
        }
        $triggers = (int) $t->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()")->fetchColumn();
        $expectedTriggers = array_sum(array_map(fn ($f) => count($f['triggers']), ddl_files()));
        printf("%s  triggers present %d / %d\n", $triggers === $expectedTriggers ? 'MATCH' : 'DIFF ', $triggers, $expectedTriggers);
        $bad += $triggers !== $expectedTriggers;
        echo $bad ? "restore-test: $bad difference(s)\n" : "restore-test: identical\n";

        return $bad ? 2 : 0;
    } finally {
        $root->exec("DROP DATABASE `$test`");   // only the scratch database created above
        echo "dropped scratch database $test\n";
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $o = opts($argv);
    try {
        exit(match ($o['command']) {
            'status' => cmd_status($o),
            'migrate' => cmd_migrate($o),
            'check' => cmd_check($o),
            'resume' => cmd_resume($o),
            'grant' => cmd_grant($o),
            'verify' => cmd_verify($o),
            'backup' => cmd_backup($o),
            'restore-test' => cmd_restore_test($o),
            default => (function () { fwrite(\STDERR, "commands: status | migrate | resume --file=NAME | check | grant | verify | backup | restore-test\n"); return 1; })(),
        });
    } catch (Throwable $e) {
        fwrite(STDERR, 'ERROR: '.$e->getMessage()."\n");
        exit(2);
    }
}
