<?php

namespace Tests\Feature\Console;

use App\Console\Commands\ReleaseStaleLocksCommand;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** docs/api-work/17: the Feed Guard releases a scheduler lock only when its job is not running (a killed run's leftover). */
class ReleaseStaleLocksCommandTest extends TestCase
{
    use RefreshDatabase;

    private function bind(array $running): void
    {
        $this->app->bind(ReleaseStaleLocksCommand::class, fn () => new class($running) extends ReleaseStaleLocksCommand
        {
            public function __construct(private array $lines)
            {
                parent::__construct();
            }

            protected function runningCommandLines(): array
            {
                return $this->lines;
            }
        });
    }

    private function heldLock(): Event
    {
        $event = app(Schedule::class)->command('marketdata:ingest-coindcx-bus')->everyMinute()->withoutOverlapping(5);
        $event->mutex->create($event);

        return $event;
    }

    private function locks(array $args): array
    {
        Artisan::call('schedule:release-stale-locks', $args);

        return json_decode(trim(Artisan::output()), true);
    }

    public function test_a_lock_whose_job_is_not_running_is_listed_and_released_only_when_named(): void
    {
        $event = $this->heldLock();
        $this->bind([]);

        $this->assertContains('marketdata:ingest-coindcx-bus', $this->locks(['--dry' => true])['stale']);
        $this->assertTrue($event->mutex->exists($event));
        $this->assertSame(['marketdata:ingest-coindcx-bus'], $this->locks(['--release' => 'marketdata:ingest-coindcx-bus'])['released']);
        $this->assertFalse($event->mutex->exists($event));
    }

    public function test_a_lock_whose_job_is_running_is_never_released(): void
    {
        $event = $this->heldLock();
        $this->bind(['/usr/bin/php8.5 artisan marketdata:ingest-coindcx-bus']);

        $out = $this->locks(['--release' => 'marketdata:ingest-coindcx-bus']);

        $this->assertNotContains('marketdata:ingest-coindcx-bus', $out['stale']);
        $this->assertTrue($event->mutex->exists($event));
    }

    public function test_the_health_json_has_the_three_pages_and_futures_quotes(): void
    {
        Http::fake(['*' => Http::response(['connected' => false], 200)]);
        Artisan::call('market:health-json');
        $out = json_decode(trim(Artisan::output()), true);

        $this->assertSame(['candles', 'scheduler', 'feeds', 'futures_quotes', 'contracts'], array_keys($out));
        $this->assertTrue($out['feeds']['ok']);
        $this->assertTrue($out['futures_quotes']['ok']);
        $this->assertSame([], $out['futures_quotes']['missing']);
    }
}
