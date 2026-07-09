<?php

namespace App\Domain\Ops;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

/**
 * The operations reference (admin) — every project artisan command with its purpose, risk, and harm,
 * plus the live schedule. Names + descriptions come from the framework; risk/harm are curated here
 * (a command's own description can't tell you whether running it is safe). Read-only; introspection only.
 */
final class CommandCatalog
{
    /** risk id => [label, tailwind color] — ordered most→least dangerous for the legend. */
    public const RISKS = [
        'destructive' => ['Destructive', 'red'],
        'session' => ['Broker session', 'purple'],
        'heavy' => ['Heavy / long-running', 'amber'],
        'write' => ['Writes data', 'blue'],
        'read' => ['Read-only', 'green'],
    ];

    /**
     * Curated risk + harm per command (name => [group, risk, harm]). Commands not listed fall back to
     * inference from the name. Harm = the honest "what happens if you run this".
     */
    private const META = [
        // Broker feed / sessions — the dangerous ones on a live single-session account.
        'kotak:connect' => ['Broker feed', 'session', 'Logs in the Kotak session on THIS host. Kotak allows one session per account — running it where the server also runs will knock the server offline and stop live capture. Run only on the capture host.'],
        'kotak:status' => ['Broker feed', 'read', 'Reads the Kotak sidecar session state. No side effects.'],
        'broker:connect' => ['Broker feed', 'session', 'Authenticates the broker feed and persists a session (smoke test). Can displace a session held elsewhere for the same account.'],
        'broker:status' => ['Broker feed', 'read', 'Shows broker session freshness. Does not re-authenticate.'],
        'feed:ensure' => ['Broker feed', 'session', 'Brings configured feed sessions live before capture (login only, no trading). Safe daily op, but it authenticates — same single-session caveat as connect.'],
        'broker:sync-executions' => ['Broker feed', 'write', 'Fetches the day\'s closed positions (read from broker) and records them. No orders placed; writes executions.'],
        'instruments:sync' => ['Broker feed', 'heavy', 'Rebuilds the instrument master from the SmartAPI scrip master (large download). Overwrites instrument reference data.'],
        'instruments:sync-kotak' => ['Broker feed', 'heavy', 'Rebuilds the instrument master from the Kotak scrip master (large download).'],
        'smartapi:probe-candles' => ['Broker feed', 'read', 'Fetches a few candles to verify SmartAPI data access. No writes.'],

        // Market data capture / warehouse.
        'market:capture-chains' => ['Market data', 'write', 'Captures one option-chain snapshot per underlying (the every-minute live feed). Writes captures; needs a live broker session.'],
        'market:capture-status' => ['Market data', 'read', 'Health check: last capture + freshness per underlying.'],
        'capture:completeness' => ['Market data', 'write', 'Scores + persists daily capture completeness. Writes a score row; harmless.'],
        'capture:watchdog' => ['Market data', 'read', 'Alerts when an open market goes stale. Read + notify only.'],
        'market:sync-candles' => ['Market data', 'heavy', 'Synchronizes candles for the watch set from provider (external API load). Writes market_candles; long-running.'],
        'dataset:ingest-candles' => ['Market data', 'heavy', 'Backfills historical candles for an instrument. Heavy provider + DB writes.'],
        'dataset:backfill-history' => ['Market data', 'heavy', 'Backfills YEARS of daily + 1-min candles for the watch set. Very long; heavy provider load. Interrupt-safe (--resume).'],
        'dataset:backfill-futures' => ['Market data', 'heavy', 'Backfills all futures contracts for an underlying + builds the continuous series. Long-running.'],
        'dataset:build-continuous' => ['Market data', 'write', 'Builds a continuous front-month series from stored candles. Writes derived candles.'],
        'dataset:scan' => ['Market data', 'read', 'Rebuilds the dataset catalog from existing storage. Reindex only.'],
        'market:gap-scan' => ['Market data', 'write', 'Scans the watch set for missing sessions, records open data_gaps. Writes gap rows.'],
        'market:gap-repair' => ['Market data', 'heavy', 'Re-fetches to fill open data_gaps from the provider. Provider load; writes candles.'],
        'market:data-health' => ['Market data', 'read', 'Reports coverage/completeness/gaps per instrument. Read-only.'],
        'market:provider-health' => ['Market data', 'write', 'Records provider health from telemetry. Writes health rows.'],
        'market:onboard' => ['Market data', 'heavy', 'Takes a new market from zero to operational (identity → sync → calendar → gaps → health). Many writes; run deliberately.'],
        'market:identity-migrate' => ['Market data', 'destructive', 'Bootstraps the canonical Identity/Provider planes + backfills candle instrument_id. Structural migration — run once, review first.'],
        'market:backfill-bhavcopy' => ['Market data', 'heavy', 'Backfills historical EOD option-chain OI from exchange bhavcopy. Large writes.'],
        'market:backfill-commentary' => ['Market data', 'write', 'Generates + stores commentary for captured frames.'],
        'market:snapshot-commentary' => ['Market data', 'write', 'Generates + stores OI-migration commentary snapshots.'],
        'market:detect-patterns' => ['Market data', 'write', 'Detects OI patterns across frames, records occurrences.'],
        'market:chain-view' => ['Market data', 'read', 'Shows derived analytics from the latest capture. Read-only.'],

        // Price Structure engine.
        'structure:build' => ['Price Structure', 'write', 'Detects + stores price-structure facts for a symbol/timeframe. Idempotent (content-hash); safe to re-run.'],
        'structure:backtest' => ['Price Structure', 'read', 'Backtests a Playbook on stored facts. Read-only (no persistence).'],
        'structure:compare' => ['Price Structure', 'read', 'Compares two detector versions. Read-only.'],
        'structure:stats' => ['Price Structure', 'read', 'Fact counts by type/symbol/timeframe. Read-only.'],
        'structure:export-dataset' => ['Price Structure', 'write', 'Exports reviewed facts as the validation dataset (writes a file).'],
        'structure:stamp-executions' => ['Price Structure', 'write', 'Stamps entry-moment structure onto executions. Additive; set-once per execution.'],

        // Option Structure engine.
        'option-structure:backfill' => ['Option Structure', 'heavy', 'Runs every historical capture through the option pipeline (Primary→Dynamics→Archetype). Idempotent + resumable, but long. --fresh TRUNCATES the option fact store first.'],

        // Forward tests.
        'forward:deploy' => ['Forward Test', 'write', 'Deploys a strategy as a forward test. Creates a forward test record.'],
        'forward:advance' => ['Forward Test', 'write', 'Advances forward tests by one snapshot. Writes snapshots.'],
        'forward:refresh-feed' => ['Forward Test', 'heavy', 'Ingests fresh candles for active tests, then advances them. Provider load.'],
        'forward:status' => ['Forward Test', 'read', 'Shows forward-test status + backtest deviation. Read-only.'],

        // Strategy / Lab.
        'strategy:backtest' => ['Strategy Lab', 'read', 'Backtests a strategy over real candles. Read-only.'],
        'strategy:evaluate' => ['Strategy Lab', 'read', 'Evaluates a strategy into trade events. Read-only.'],
        'strategy:signals' => ['Strategy Lab', 'read', 'Explores a strategy\'s entry signals. Read-only.'],
        'strategy:simulate' => ['Strategy Lab', 'read', 'Simulates capital growth net of costs. Read-only.'],
        'analytics:report' => ['Strategy Lab', 'read', 'Renders an analytics report. Read-only.'],

        // Seeds / demo — these WRITE demo data into a user/account.
        'seed:golden-set' => ['Seeds / demo', 'destructive', 'Applies the Golden Analytical Set (5 personas + scenarios) — creates/overwrites demo users + data. Not for production accounts.'],
        'seed:scenario' => ['Seeds / demo', 'write', 'Runs one scenario against an existing user. Writes demo trades to that user.'],
        'seed:list' => ['Seeds / demo', 'read', 'Lists registered personas/scenarios. Read-only.'],
        'seed:verify-golden' => ['Seeds / demo', 'read', 'Verifies Golden Set invariants. Read-only.'],
        'lab:seed-strategies' => ['Seeds / demo', 'write', 'Seeds study example strategies (idempotent).'],
        'lab:seed-verdict-demo' => ['Seeds / demo', 'write', 'Seeds one demo strategy + thesis for a user.'],
        'lab:seed-sequential-demo' => ['Seeds / demo', 'write', 'Seeds a sequential demo Process strategy for a user.'],

        // Migration.
        'migration:dry-run' => ['Migration', 'read', 'Previews the legacy→execution migration. NO WRITES.'],
        'migration:provision-strategies' => ['Migration', 'write', 'Ensures each legacy user has a "Legacy Trades" strategy. Additive.'],

        // Admin / ops.
        'db:pull' => ['Admin / ops', 'destructive', 'Pulls the online DB into local over SSH — OVERWRITES local data. Never run against production.'],
    ];

    public function commands(): Collection
    {
        $scheduled = $this->scheduledByName();

        return collect(Artisan::all())
            ->filter(fn ($cmd) => str_starts_with($cmd::class, 'App\\'))
            ->map(function ($cmd) use ($scheduled) {
                $name = $cmd->getName();
                $meta = isset(self::META[$name])
                    ? ['group' => self::META[$name][0], 'risk' => self::META[$name][1], 'harm' => self::META[$name][2]]
                    : $this->infer($name);

                return [
                    'name' => $name,
                    'description' => $cmd->getDescription() ?: '—',
                    'group' => $meta['group'],
                    'risk' => $meta['risk'],
                    'harm' => $meta['harm'],
                    'schedule' => $scheduled[$name] ?? null,
                ];
            })
            ->sortBy([['group', 'asc'], ['name', 'asc']])
            ->values();
    }

    /** The live schedule, one row per scheduled command. */
    public function schedule(): Collection
    {
        return collect($this->bootedSchedule()->events())->map(function ($event) {
            $expr = $event->getExpression();

            return [
                'command' => $this->commandName($event->command ?? $event->getSummaryForDisplay()),
                'summary' => $event->getSummaryForDisplay(),
                'cron' => $expr,
                'timezone' => $event->timezone ? (string) $event->timezone : config('app.timezone'),
                'next' => $this->nextRun($expr, $event->timezone),
            ];
        })->values();
    }

    /** @return array<string,array{cron:string,next:?string}> name => schedule */
    private function scheduledByName(): array
    {
        return $this->schedule()
            ->filter(fn ($e) => $e['command'] !== null)
            ->keyBy('command')
            ->map(fn ($e) => ['cron' => $e['cron'], 'next' => $e['next']])
            ->all();
    }

    private function bootedSchedule(): Schedule
    {
        $schedule = app(Schedule::class);
        if ($schedule->events() === [] && file_exists(base_path('routes/console.php'))) {
            try {
                require base_path('routes/console.php'); // registers Schedule::command(...) into the singleton
            } catch (\Throwable) {
                // already loaded / harmless in this context
            }
            $schedule = app(Schedule::class);
        }

        return $schedule;
    }

    private function nextRun(string $cron, $tz): ?string
    {
        try {
            $zone = $tz ? (string) $tz : config('app.timezone');

            return (new CronExpression($cron))->getNextRunDate('now', 0, false, $zone)->format('D d M · H:i').' '.$zone;
        } catch (\Throwable) {
            return null;
        }
    }

    private function commandName(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (preg_match('/artisan[\'"]?\s+([^\s\'"]+)/', $raw, $m)) {
            return $m[1];
        }

        return preg_match('/^[a-z0-9:_-]+$/i', $raw) ? $raw : null;
    }

    /** @return array{group:string,risk:string,harm:string} */
    private function infer(string $name): array
    {
        $risk = match (true) {
            Str::contains($name, ['status', 'stats', ':list', 'show', 'scan', 'probe', 'health', 'dry-run', 'view', 'completeness', 'watchdog']) => 'read',
            Str::contains($name, ['connect', 'ensure']) => 'session',
            Str::contains($name, ['grant', 'wipe', 'db:pull', 'golden-set']) => 'destructive',
            Str::contains($name, ['backfill', 'sync', 'ingest', 'onboard', 'identity-migrate']) => 'heavy',
            default => 'write',
        };

        $group = match (true) {
            Str::startsWith($name, ['market:', 'dataset:', 'capture:']) => 'Market data',
            Str::startsWith($name, ['broker:', 'kotak:', 'feed:', 'smartapi:', 'instruments:']) => 'Broker feed',
            Str::startsWith($name, 'structure:') => 'Price Structure',
            Str::startsWith($name, 'option-structure:') => 'Option Structure',
            Str::startsWith($name, 'forward:') => 'Forward Test',
            Str::startsWith($name, ['strategy:', 'lab:', 'analytics:']) => 'Strategy Lab',
            Str::startsWith($name, 'seed:') => 'Seeds / demo',
            Str::startsWith($name, 'migration:') => 'Migration',
            Str::startsWith($name, ['library:', 'today:']) => 'Strategy Lab',
            default => 'Admin / ops',
        };

        $harm = match ($risk) {
            'read' => 'Read-only — safe to run anytime.',
            'session' => 'Authenticates an external session — mind the single-session broker caveat.',
            'destructive' => 'Can overwrite or wipe data / escalate privilege — review before running, especially on production.',
            'heavy' => 'Long-running with heavy provider/DB load — run off-peak.',
            default => 'Writes data (generally additive/idempotent).',
        };

        return compact('group', 'risk', 'harm');
    }
}
