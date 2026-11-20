<?php

namespace App\Domain\MarketData\Services;

use App\Domain\Dataset\Models\MarketCandle;
use App\Domain\MarketData\Models\OptionChainCapture;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;

/**
 * Scheduler health for the Operations Center.
 *
 * DOCTRINE (see docs/architecture/SCHEDULER_DOCTRINE.md): this page reflects the REAL schedule —
 * it enumerates every event registered in routes/console.php, so any `Schedule::command(...)` you
 * add appears here automatically with zero changes to this class. Each job reports one of:
 *   • disabled — its `->when()` gate is currently false (config off); NOT a fault
 *   • stalled  — a minute-cadence job that should be producing during an open market but isn't
 *   • firing   — a minute job producing fresh artifacts during market hours
 *   • waiting  — a minute job outside market hours
 *   • scheduled— a periodic job, enabled, with a known next run
 * The two non-backfillable minute jobs (capture, live candles) additionally carry an artifact-
 * freshness check, because "scheduled" is not "producing". Read-only.
 */
final class SchedulerHealth
{
    /** A minute-cadence job with nothing fresher than this while a market is open is stalled. */
    public const STALE_MINUTES = 6;

    public function __construct(
        private readonly MarketSession $session,
        private readonly Application $app,
    ) {}

    public function snapshot(): array
    {
        $now = CarbonImmutable::now('Asia/Kolkata');
        $anyOpen = $this->session->isOpen('nse', $now) || $this->session->isOpen('mcx', $now);

        // Live "is it actually producing?" signal for the two non-backfillable minute jobs.
        $freshness = [
            'market:capture-chains' => $this->toIst(OptionChainCapture::query()->max('captured_at')),
            'candles:sync-live' => $this->toIst(MarketCandle::query()->where('granularity', 'm1')->max('ts')),
        ];

        $jobs = [];
        foreach ($this->events() as $event) {
            $jobs[] = $this->describe($event, $now, $anyOpen, $freshness);
        }

        // Stable display order: problems first, then by next run.
        usort($jobs, fn ($a, $b) => [$this->rank($a['status']), $a['nextRunTs'] ?? PHP_INT_MAX]
            <=> [$this->rank($b['status']), $b['nextRunTs'] ?? PHP_INT_MAX]);

        return [
            'healthy' => collect($jobs)->doesntContain(fn ($j) => $j['status'] === 'stalled'),
            'asOf' => $now,
            'anyMarketOpen' => $anyOpen,
            'gates' => [
                'capture.enabled' => (bool) config('marketdata.capture.enabled'),
                'sync.enabled' => (bool) config('marketdata.sync.enabled'),
                'brokerfeed.auto_sync' => (bool) config('brokerfeed.auto_sync'),
                'forward.auto_advance' => (bool) config('validation.forward_auto_advance'),
            ],
            'jobs' => $jobs,
            'total' => count($jobs),
        ];
    }

    /**
     * Every scheduled event. The schedule is registered in routes/console.php via the Schedule
     * facade, which the console kernel loads — but a web request never boots that, so we resolve a
     * shared Schedule and require the routes file once to populate it. Idempotent: if the console
     * already loaded it (events present), we don't re-require.
     *
     * @return array<int, Event>
     */
    private function events(): array
    {
        if (! $this->app->resolved(Schedule::class)) {
            $this->app->instance(Schedule::class, new Schedule);
        }

        $schedule = $this->app->make(Schedule::class);

        if ($schedule->events() === []) {
            require $this->app->basePath('routes/console.php');
            $schedule = $this->app->make(Schedule::class);
        }

        return $schedule->events();
    }

    private function describe(Event $event, CarbonImmutable $now, bool $anyOpen, array $freshness): array
    {
        $command = $this->commandName($event);
        $enabled = $this->gatesPass($event);                 // its ->when() gates, evaluated now
        $isMinute = str_starts_with((string) $event->expression, '* ');
        $nextRun = $this->nextRun($event);

        $status = match (true) {
            ! $enabled => 'disabled',
            $isMinute && $anyOpen && $this->isStale(strtok($command, ' '), $freshness, $now) => 'stalled',  // by the bare command: the schedule adds options (--minutes=10)
            $isMinute && $anyOpen => 'firing',
            $isMinute => 'waiting',        // minute job, but market closed
            default => 'scheduled',        // periodic job — enabled, next run known
        };

        return [
            'command' => $command,
            'description' => $event->description,
            'cron' => (string) $event->expression,
            'timezone' => (string) ($event->timezone ?? config('app.timezone')),
            'nextRun' => $nextRun?->format('d M H:i'),
            'nextRunTs' => $nextRun?->getTimestamp(),
            'enabled' => $enabled,
            'status' => $status,
            'lastAt' => ($f = $freshness[strtok($command, ' ')] ?? null) ? $f->format('H:i') : null,
        ];
    }

    /** A minute job is stale if its freshest artifact is older than the threshold (or absent). */
    private function isStale(string $command, array $freshness, CarbonImmutable $now): bool
    {
        if (! array_key_exists($command, $freshness)) {
            return false; // no artifact mapping — can't call it stalled, only enabled/next-run
        }
        $last = $freshness[$command];

        return $last === null || abs($last->diffInMinutes($now)) > self::STALE_MINUTES;
    }

    /**
     * The event's ->when() gates only. filtersPass() also runs the ->withoutOverlapping() skip, which takes and
     * releases a cache lock per event: two database writes each (32 on this page, ~5 s on the T40's disk, F51).
     * "Is it switched on" never needs that.
     */
    private function gatesPass(Event $event): bool
    {
        $filters = (fn () => $this->filters)->call($event);
        foreach ($filters as $callback) {
            if (! $this->app->call($callback)) {
                return false;
            }
        }

        return true;
    }

    private function commandName(Event $event): string
    {
        // "'/usr/bin/php' 'artisan' market:capture-chains --session=nifty > '/dev/null' 2>&1"
        //   → "market:capture-chains --session=nifty"
        // Binary/artisan are single-quoted on Linux ('artisan') and double-quoted on Windows ("artisan").
        $summary = $event->buildCommand();
        if (preg_match('/artisan[\'"]?\s+(.*)$/', $summary, $m)) {
            $summary = $m[1];
        }
        // Drop the trailing output redirection the scheduler appends.
        $summary = preg_replace('/\s*>.*$/', '', $summary);

        return trim((string) $summary);
    }

    private function nextRun(Event $event): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::instance($event->nextRunDate())->timezone('Asia/Kolkata');
        } catch (\Throwable) {
            return null;
        }
    }

    private function rank(string $status): int
    {
        return ['stalled' => 0, 'disabled' => 1, 'firing' => 2, 'waiting' => 3, 'scheduled' => 4][$status] ?? 9;
    }

    private function toIst(mixed $value): ?CarbonImmutable
    {
        return $value ? CarbonImmutable::parse($value)->timezone('Asia/Kolkata') : null;
    }
}
