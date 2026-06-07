<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Contracts\BrokerExecutionFetcher;
use App\Domain\BrokerFeed\Enums\BrokerSessionStatus;
use App\Domain\BrokerFeed\Models\BrokerSession;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Services\BrokerFeedManager;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * SA-2 read-only smoke: pull the day's closed positions from the broker and
 * show them as IMP-1 NormalizedRows. Materialisation into executions and the
 * composition UI come in SA-2b. Requires a Trading-API key (a Market Feeds
 * key returns "Invalid API Key" on the position endpoint).
 */
class BrokerSyncExecutionsCommand extends Command
{
    protected $signature = 'broker:sync-executions
        {--user= : Operating user id (defaults to the first user)}
        {--date= : Trading date Y-m-d (defaults to today)}
        {--all : Run for every connected user (the scheduled opt-in path)}
        {--raw : Dump the raw position-book payload keys instead of normalised rows}';

    protected $description = 'Fetch the day\'s closed positions from the broker feed (read-only).';

    public function handle(
        BrokerExecutionFetcher $fetcher,
        BrokerFeedManager $manager,
        SmartApiClient $client,
    ): int {
        if ($this->option('all')) {
            return $this->syncAllConnected($fetcher);
        }

        $user = $this->resolveUser();

        if ($user === null) {
            $this->error('No user found. Pass --user=<id> or seed a user first.');

            return self::FAILURE;
        }

        $date = $this->option('date')
            ? CarbonImmutable::parse((string) $this->option('date'))
            : CarbonImmutable::now();

        try {
            if ($this->option('raw')) {
                $session = $manager->ensureFresh($user->id);
                $positions = $client->getPositionBook($session->jwtToken);
                $this->line('Positions returned: ' . count($positions));
                if ($positions !== []) {
                    $this->line('Keys: ' . implode(', ', array_keys($positions[0])));
                    $this->line(json_encode($positions[0], JSON_PRETTY_PRINT));
                }

                return self::SUCCESS;
            }

            $rows = $fetcher->fetchClosedPositions($user->id, $date);
        } catch (Throwable $e) {
            $this->error('Fetch failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->warn('No closed positions for ' . $date->toDateString() . '.');

            return self::SUCCESS;
        }

        $this->table(
            ['symbol', 'exch', 'buy', 'sell', 'realised'],
            array_map(fn ($row) => [
                $row->symbolRaw,
                $row->exchange,
                $row->buyQty . ' @ ' . $row->buyAvgPrice,
                $row->sellQty . ' @ ' . $row->sellAvgPrice,
                $row->realizedPnl,
            ], $rows),
        );

        $this->info(count($rows) . ' closed position(s) — ready for composition (SA-2b).');

        return self::SUCCESS;
    }

    /**
     * Read-only sweep over every connected user. Reports how many closed
     * positions are available to import; it does NOT auto-compose or
     * materialize — composition stays a trader decision (auto-ingest only).
     */
    private function syncAllConnected(BrokerExecutionFetcher $fetcher): int
    {
        $date = $this->option('date')
            ? CarbonImmutable::parse((string) $this->option('date'))
            : CarbonImmutable::now();

        $userIds = BrokerSession::query()
            ->where('status', BrokerSessionStatus::Active->value)
            ->pluck('user_id')
            ->unique();

        if ($userIds->isEmpty()) {
            $this->info('No connected users — nothing to sync.');

            return self::SUCCESS;
        }

        foreach ($userIds as $userId) {
            try {
                $rows = $fetcher->fetchClosedPositions((int) $userId, $date);
                $this->line("User #{$userId}: ".count($rows).' closed position(s) ready to import.');
            } catch (Throwable $e) {
                $this->warn("User #{$userId}: fetch failed — {$e->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    private function resolveUser(): ?User
    {
        $id = $this->option('user');

        return $id !== null
            ? User::find((int) $id)
            : User::query()->orderBy('id')->first();
    }
}
