<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

/**
 * Pull the online (production) database into the local one — the DB counterpart
 * to a git pull. Config + credentials live in config/dbpull.php (read from the
 * gitignored .env). See that file for the append-only-vs-full strategy.
 *
 * Safety: refuses to run in production, backs up the local DB first, and dumps
 * happen on the server over SSH so prod MySQL needs no public port.
 */
final class DbPullCommand extends Command
{
    protected $signature = 'db:pull
        {--force : Skip the confirmation prompt}
        {--full : Ignore watermarks and reload every table fully}
        {--no-backup : Skip the local safety backup (faster, riskier)}
        {--dry-run : Show the plan (tables + watermarks) without changing anything}';

    protected $description = 'Incrementally pull the online database into local over SSH';

    public function handle(): int
    {
        if ($this->getLaravel()->environment('production')) {
            $this->error('db:pull refuses to run in production — it OVERWRITES the local DB. Aborting.');

            return self::FAILURE;
        }

        $cfg = config('dbpull');

        foreach (['ssh.host', 'ssh.user', 'remote.database', 'remote.user'] as $required) {
            if (blank(data_get($cfg, $required))) {
                $this->error("Missing config: dbpull.{$required}. Fill the DB_PULL_* vars in your .env (see .env.example).");

                return self::FAILURE;
            }
        }

        $local = config('database.connections.'.config('database.default'));
        if (($local['driver'] ?? null) !== 'mysql') {
            $this->error('db:pull only supports a mysql local connection (current: '.($local['driver'] ?? 'none').').');

            return self::FAILURE;
        }

        // Classify local tables into incremental (append-only) vs full reload.
        $plan = $this->buildPlan($cfg, $local);

        $this->line('');
        $this->info("Pull plan — {$cfg['remote']['database']} @ {$cfg['ssh']['user']}@{$cfg['ssh']['host']} → local {$local['database']}");
        $this->table(
            ['Table', 'Mode', 'Local rows / watermark'],
            collect($plan['incremental'])->map(fn ($w, $t) => [$t, 'incremental (id > '.$w.')', $w])
                ->merge(collect($plan['full'])->map(fn ($t) => [$t, 'full reload', '—']))
                ->values()
                ->all()
        );

        if ($this->option('dry-run')) {
            $this->comment('Dry run — nothing changed.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm("This OVERWRITES local '{$local['database']}'. Continue?", false)) {
            $this->comment('Aborted.');

            return self::SUCCESS;
        }

        if (! $this->option('no-backup')) {
            $this->backupLocal($cfg, $local);
        }

        $remoteSql = $this->fetchRemote($cfg, $plan);
        if ($remoteSql === null) {
            return self::FAILURE;
        }

        $this->components->task('Importing into local', fn () => $this->importLocal($cfg, $local, $remoteSql));

        @unlink($remoteSql);

        $this->components->task('Applying any newer local migrations', function () {
            $this->callSilent('migrate', ['--force' => true]);

            return true;
        });

        $this->newLine();
        $this->info('✔ db:pull complete.');

        return self::SUCCESS;
    }

    /**
     * @return array{incremental: array<string,int>, full: list<string>}
     */
    /**
     * A local table db:pull must never dump, drop or reload: the explicit ignore list, plus every table whose name
     * starts with an ignore prefix (TradeGenome Sentinel's local-only `sentinel_*` research tables). Case-insensitive,
     * because Windows MySQL runs with lower_case_table_names=1.
     */
    public static function isProtected(string $table, array $cfg): bool
    {
        $t = strtolower($table);
        if (in_array($t, array_map('strtolower', $cfg['ignore'] ?? []), true)) {
            return true;
        }
        foreach ($cfg['ignore_prefixes'] ?? [] as $prefix) {
            if ($prefix !== '' && str_starts_with($t, strtolower($prefix))) {
                return true;
            }
        }

        return false;
    }

    private function buildPlan(array $cfg, array $local): array
    {
        $appendOnly = array_flip($cfg['append_only']);

        // Scope strictly to the local database. Schema::getTableListing() returns every
        // schema the connection user can see (e.g. an unrelated 'marketplace' db on the
        // same server), so we query information_schema for this database only.
        $localTables = collect(DB::select(
            'select table_name as name from information_schema.tables '
            .'where table_schema = ? and table_type = ? order by table_name',
            [$local['database'], 'BASE TABLE']
        ))
            ->pluck('name')
            ->reject(fn ($t) => self::isProtected($t, $cfg))
            ->values();

        // Bootstrap: a fresh/empty local DB — full-reload everything from prod.
        $hasData = $localTables->reject(fn ($t) => $t === 'migrations')->isNotEmpty();
        if (! $hasData || $this->option('full')) {
            return [
                'incremental' => [],
                'full' => $localTables->all() ?: $cfg['append_only'],
            ];
        }

        $incremental = [];
        $full = [];
        foreach ($localTables as $t) {
            if (isset($appendOnly[$t]) && Schema::hasColumn($t, 'id')) {
                $incremental[$t] = (int) (DB::table($t)->max('id') ?? 0);
            } else {
                $full[] = $t;
            }
        }

        return ['incremental' => $incremental, 'full' => $full];
    }

    private function backupLocal(array $cfg, array $local): void
    {
        File::ensureDirectoryExists($cfg['backup_path']);
        $file = $cfg['backup_path'].DIRECTORY_SEPARATOR.$local['database'].'-'.now()->format('Ymd-His').'.sql';

        $this->components->task("Backing up local → {$file}", function () use ($cfg, $local, $file) {
            $cmd = [
                $cfg['binaries']['mysqldump'],
                '--host='.$local['host'], '--port='.$local['port'], '--user='.$local['username'],
                '--single-transaction', '--no-tablespaces', '--add-drop-table',
                '--set-gtid-purged=OFF', $local['database'],
            ];

            return $this->runToFile($cmd, $file, ['MYSQL_PWD' => (string) $local['password']]);
        });
    }

    /** Returns the path to the fetched .sql, or null on failure. */
    private function fetchRemote(array $cfg, array $plan): ?string
    {
        $script = $this->remoteDumpScript($cfg, $plan);

        File::ensureDirectoryExists(storage_path('app/db-pull'));
        $out = storage_path('app/db-pull/remote-'.now()->format('Ymd-His').'.sql');

        $ssh = $this->sshCommand($cfg);
        if ($ssh === null) {
            return null;
        }

        $ok = false;
        $this->components->task('Dumping remote over SSH', function () use ($ssh, $script, $out, &$ok) {
            $ok = $this->runToFile($ssh, $out, [], $script);

            return $ok;
        });

        return $ok ? $out : null;
    }

    /**
     * Build the remote shell transport command.
     * - SSH key → OpenSSH `ssh -i …`
     * - SSH password (no key) → PuTTY `plink -pw …` (non-interactive on Windows)
     *
     * @return list<string>|null
     */
    private function sshCommand(array $cfg): ?array
    {
        $host = $cfg['ssh']['user'].'@'.$cfg['ssh']['host'];
        $port = (string) $cfg['ssh']['port'];
        $key = $cfg['ssh']['key'] ?? null;
        $password = $cfg['ssh']['password'] ?? null;

        if (filled($key)) {
            return array_values(array_filter([
                $cfg['binaries']['ssh'],
                '-p', $port,
                '-o', 'StrictHostKeyChecking=accept-new',
                '-i', $key,
                $host,
                'bash', '-s',
            ]));
        }

        if (filled($password)) {
            $plink = $this->resolvePlinkBinary($cfg);
            if ($plink === null) {
                $this->error('DB_PULL_SSH_PASS is set but plink.exe was not found. Install PuTTY or set DB_PULL_SSH_BIN to plink.');

                return null;
            }

            // Host key must already be cached in PuTTY (see docs / one-time:
            //   echo y | plink -ssh -P PORT -pw … user@host exit
            // We intentionally do not shell out here — failed Process runs can
            // echo "-pw …" in exception messages.
            return [
                $plink,
                '-ssh',
                '-P', $port,
                '-pw', (string) $password,
                '-batch',
                $host,
                'bash', '-s',
            ];
        }

        $this->error('Set DB_PULL_SSH_KEY (preferred) or DB_PULL_SSH_PASS in .env for non-interactive SSH.');

        return null;
    }

    private function resolvePlinkBinary(array $cfg): ?string
    {
        $configured = $cfg['binaries']['ssh'] ?? null;
        if (is_string($configured) && str_contains(strtolower($configured), 'plink') && is_file($configured)) {
            return $configured;
        }

        foreach ([
            'C:\\Program Files\\PuTTY\\plink.exe',
            'C:\\Program Files (x86)\\PuTTY\\plink.exe',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The bash script fed to `ssh … bash -s`. Passing it on stdin avoids all
     * cross-shell quoting headaches (Windows cmd → ssh → remote bash).
     */
    private function remoteDumpScript(array $cfg, array $plan): string
    {
        $r = $cfg['remote'];
        $base = sprintf(
            'mysqldump --host=%s --port=%d --user=%s --single-transaction --no-tablespaces --set-gtid-purged=OFF --skip-comments',
            $this->bashArg($r['host']), $r['port'], $this->bashArg($r['user'])
        );

        $connCheck = sprintf(
            'mysql --host=%s --port=%d --user=%s -N -e %s',
            $this->bashArg($r['host']), $r['port'], $this->bashArg($r['user']), $this->bashArg('SELECT 1')
        );

        $lines = [
            'export MYSQL_PWD='.$this->bashArg((string) $r['password']),
            'set -e',
            $connCheck.' > /dev/null', // fail fast on bad creds / unreachable db
            'set +e',                  // then tolerate a local-only table (no remote match)
        ];
        $db = $this->bashArg($r['database']);

        // Full-reload tables: DROP+CREATE+data (authoritative prod schema + rows).
        if ($plan['full'] !== []) {
            $tables = implode(' ', array_map(fn ($t) => $this->bashArg($t), $plan['full']));
            $lines[] = "{$base} --add-drop-table {$db} {$tables}";
        }

        // Incremental tables: data only, idempotent insert-ignore, rows above the watermark.
        foreach ($plan['incremental'] as $table => $watermark) {
            $lines[] = sprintf(
                '%s --no-create-info --insert-ignore --where=%s %s %s',
                $base, $this->bashArg("id > {$watermark}"), $db, $this->bashArg($table)
            );
        }

        return implode("\n", $lines)."\n";
    }

    /** POSIX single-quote escaping for the remote bash script (local OS independent). */
    private function bashArg(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    private function importLocal(array $cfg, array $local, string $sqlFile): bool
    {
        $cmd = [
            $cfg['binaries']['mysql'],
            '--host='.$local['host'], '--port='.$local['port'], '--user='.$local['username'],
            $local['database'],
        ];

        $result = Process::env(['MYSQL_PWD' => (string) $local['password']])
            ->timeout(0)
            ->input(fopen($sqlFile, 'r'))
            ->run($cmd);

        if ($result->failed()) {
            $this->error('Import failed: '.$result->errorOutput());

            return false;
        }

        return true;
    }

    /** Run a command, streaming stdout to $file. $input is fed on stdin. */
    private function runToFile(array $cmd, string $file, array $env = [], ?string $input = null): bool
    {
        $fh = fopen($file, 'w');

        $proc = Process::timeout(0)->env($env);
        if ($input !== null) {
            $proc = $proc->input($input);
        }

        $result = $proc->run($cmd, function (string $type, string $buffer) use ($fh) {
            if ($type === 'out') {
                fwrite($fh, $buffer);
            } elseif (trim($buffer) !== '') {
                $this->line('  '.trim($buffer));
            }
        });

        fclose($fh);

        if ($result->failed()) {
            $this->error('Command failed: '.implode(' ', $cmd));

            return false;
        }

        return true;
    }
}
