<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Symfony\Component\Process\Process;

/**
 * Leftover scheduler locks (docs/api-work/17, the Feed Guard): a job whose withoutOverlapping lock is held while no
 * process of it is running — its run was killed (a scheduler restart, 23 Nov 08:47 UTC) and the lock would block it
 * until it expires. --dry lists them; --release=a,b releases exactly those (the Feed Guard releases only a lock it saw
 * stale on two checks a minute apart, so a job that is just starting is never touched). A held lock whose job is running
 * is never released. JSON out.
 */
class ReleaseStaleLocksCommand extends Command
{
    protected $signature = 'schedule:release-stale-locks {--dry : only list} {--release= : comma-separated commands to release}';

    protected $description = 'List or release scheduler locks whose job is not running (leftovers of a killed run)';

    public function handle(Schedule $schedule): int
    {
        $running = $this->runningCommandLines();
        $wanted = array_filter(array_map('trim', explode(',', (string) $this->option('release'))));
        $stale = [];
        $released = [];
        foreach ($schedule->events() as $event) {
            if (! $event->withoutOverlapping || ! $event->mutex->exists($event)) {
                continue;
            }
            $cmd = self::commandName($event);
            if ($cmd === null || $this->isRunning($cmd, $running)) {
                continue;
            }
            $stale[] = $cmd;
            if (! $this->option('dry') && in_array($cmd, $wanted, true)) {
                $event->mutex->forget($event);
                $released[] = $cmd;
            }
        }
        $this->line((string) json_encode(['stale' => $stale, 'released' => $released], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /** "market:capture-chains --session=nse --provider=kotak --delay=5" from the event's full command line. */
    public static function commandName(Event $event): ?string
    {
        $line = (string) $event->command;
        if (! preg_match("/artisan['\"]?\\s+(.*)$/", $line, $m)) {
            return null;
        }

        return trim((string) preg_replace('/\s*>.*$/', '', str_replace(["'", '"'], '', $m[1])));
    }

    private function isRunning(string $cmd, array $lines): bool
    {
        foreach ($lines as $l) {
            if (str_contains($l, 'artisan '.$cmd) && ! str_contains($l, 'schedule:finish')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    protected function runningCommandLines(): array
    {
        $p = new Process(['ps', '-eo', 'args']);
        $p->run();

        return $p->isSuccessful() ? explode("\n", str_replace(["'", '"'], '', $p->getOutput())) : [];
    }
}
