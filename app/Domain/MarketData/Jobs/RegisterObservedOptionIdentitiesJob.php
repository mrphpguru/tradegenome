<?php

namespace App\Domain\MarketData\Jobs;

use App\Domain\MarketData\Identity\Services\OptionIdentityRegistrar;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Canonical identity for option contracts a live capture saw for the first time, OFF the capture path.
 *
 * Why a job (T40, 30 Nov 2026 09:01 IST): the MCX open after a month roll brought whole new boards (GOLD 225 strikes,
 * SILVER 264). Registering them inline cost minutes inside the capture run, as one transaction holding hundreds of
 * row locks: the run overran its 2-min scheduler lock, the next minute's run started beside it, both inserted the
 * same `instruments` rows, and MySQL answered with deadlocks and lock-wait timeouts. 09:01 and 09:03 were lost for
 * every MCX underlying, and option-chain minutes can never be fetched later.
 *
 * Now the capture only checks (one indexed lookup) and hands the new contracts here:
 *  - ShouldBeUnique per (underlying, expiry): a board seen every minute is queued once until it is done;
 *  - one registrar at a time across the whole app (a cache lock), so two registrations never race;
 *  - small batches, each its own short transaction, retried on a deadlock — locks are held for milliseconds.
 * Idempotent: whatever is already registered is skipped by unseen().
 */
final class RegisterObservedOptionIdentitiesJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const BATCH = 20;

    public int $tries = 5;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    /** @param list<float|int|string> $strikes */
    public function __construct(
        public readonly string $exchange,
        public readonly string $underlying,
        public readonly string $expiry,
        public readonly array $strikes,
    ) {}

    public function uniqueId(): string
    {
        return strtoupper($this->underlying).'|'.$this->expiry;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(OptionIdentityRegistrar $registrar): void
    {
        Cache::lock('option-identity-registrar', $this->timeout)->block(120, function () use ($registrar) {
            $new = $registrar->unseen(array_map(fn ($strike) => (object) [
                'exchange' => $this->exchange, 'underlying' => $this->underlying,
                'expiry_date' => $this->expiry, 'strike' => $strike,
            ], $this->strikes));

            if ($new === []) {
                return;
            }

            $instruments = 0;
            $rejected = 0;
            foreach (array_chunk($new, self::BATCH) as $batch) {
                $counts = $this->withDeadlockRetry(fn () => $registrar->registerObservedContracts($batch));
                $instruments += $counts['instruments'];
                $rejected += $counts['beyond_horizon'] + $counts['invalid_strike'] + $counts['skipped'];
            }

            Log::info('Registered canonical identity for newly observed option contracts', [
                'underlying' => $this->underlying, 'expiry' => $this->expiry,
                'contracts' => count($new), 'instruments' => $instruments, 'rejected' => $rejected,
            ]);
        });
    }

    /** A batch that meets another writer's lock is re-run (it is idempotent), never dropped. */
    private function withDeadlockRetry(callable $work): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $work();
            } catch (DeadlockException|QueryException $e) {
                $transient = $e instanceof DeadlockException
                    || in_array((string) ($e->errorInfo[1] ?? ''), ['1205', '1213'], true);
                if (! $transient || $attempt >= 5) {
                    throw $e;
                }
                usleep(200_000 * $attempt);
            }
        }
    }
}
