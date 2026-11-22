<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sentinel's tables come under Laravel migrations (SC-1 R7: every schema change is a Laravel migration), retiring
 * Sentinel's own schema tool (database/sentinel/sentinel_db.php, its ddl/ folder and its ledger table
 * sentinel_schema_migrations — a second migration system).
 *
 * The DDL is kept as SQL in database/migrations/sentinel/ (append-only triggers included, MySQL only):
 *   - a database the old tool built (every file in its ledger) keeps its tables as they are;
 *   - a fresh database gets them created from those files.
 *
 * Seven tables of removed features are dropped (owner 22 Nov 2026: "no garbage"); all were empty on the T40:
 * candidates, candidate_transitions, research_runs, sim_trades, shadow_observations, reviews, orderbook_samples.
 */
return new class extends Migration
{
    private const DIR = __DIR__.'/sentinel';

    /** Children before parents (sim_trades → candidates / research_runs, …). */
    private const DROP = [
        'sentinel_candidate_transitions', 'sentinel_shadow_observations', 'sentinel_sim_trades',
        'sentinel_candidates', 'sentinel_research_runs', 'sentinel_reviews', 'sentinel_orderbook_samples',
    ];

    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return; // MySQL-only DDL (triggers with SIGNAL); nothing on the PHP side reads these tables in tests
        }
        $files = $this->files();
        if (Schema::hasTable('sentinel_schema_migrations')) {
            $applied = DB::table('sentinel_schema_migrations')->pluck('file')->all();
            $kept = array_keys($files);
            $missing = array_diff($kept, $applied);
            if ($missing !== []) {
                throw new RuntimeException('Sentinel schema not current, the old tool never applied: '.implode(', ', $missing));
            }
        } else {
            // The append-only triggers: with binary logging on, MySQL lets a non-admin create them only when it trusts
            // trigger creators. Checked before anything is created, so a fresh database is never left half-built.
            $mysql = DB::selectOne('SELECT @@log_bin AS log_bin, @@log_bin_trust_function_creators AS trusted');
            if ((int) $mysql->log_bin === 1 && (int) $mysql->trusted !== 1) {
                throw new RuntimeException('Sentinel\'s append-only triggers need, once, as the MySQL admin: '
                    .'SET PERSIST log_bin_trust_function_creators = 1; then run php artisan migrate again.');
            }
            foreach ($files as $statements) {
                foreach ($statements as $sql) {
                    DB::unprepared($sql);
                }
            }
        }
        foreach (self::DROP as $table) {
            Schema::dropIfExists($table); // its append-only triggers go with it
        }
        Schema::dropIfExists('sentinel_schema_migrations');
    }

    public function down(): void
    {
        // The dropped tables held no rows and their features are gone; the old tool is not coming back.
    }

    /** @return array<string, list<string>> file → statements, in file order */
    private function files(): array
    {
        $out = [];
        foreach (glob(self::DIR.'/[0-9][0-9][0-9][0-9]_*.sql') as $path) {
            $sql = str_replace("\r\n", "\n", (string) file_get_contents($path));
            $out[basename($path)] = array_values(array_filter(array_map(
                fn ($s) => rtrim(trim($s), ";\n "), explode(";\n", $sql)), 'strlen'));
        }
        ksort($out);

        return $out;
    }
};
