<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\DTOs\BrokerProfileSnapshot;
use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiClient;
use App\Domain\BrokerFeed\Services\BrokerFeedManager;
use App\Models\User;
use Illuminate\Console\Command;
use Throwable;

class BrokerConnectCommand extends Command
{
    protected $signature = 'broker:connect {--user= : Operating user id (defaults to the first user)}';

    protected $description = 'Authenticate the broker feed and persist a session (live smoke test).';

    public function handle(BrokerFeedManager $manager, SmartApiClient $client): int
    {
        $user = $this->resolveUser();

        if ($user === null) {
            $this->error('No user found. Pass --user=<id> or seed a user first.');

            return self::FAILURE;
        }

        $this->info("Connecting {$manager->provider()->label()} for user #{$user->id}…");

        try {
            $session = $manager->authenticate($user->id);
        } catch (Throwable $e) {
            $this->error('Authentication failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->line('Session   : ' . $session->status->value
            . ' (issued ' . ($session->issuedAt?->toDateTimeString() ?? '-') . ')');
        $this->line('Feed token: ' . ($session->feedToken !== null ? 'received' : 'none'));

        try {
            $profile = BrokerProfileSnapshot::fromArray($client->getProfile($session->jwtToken));
            $this->line('Name      : ' . $profile->name);
            $this->line('Exchanges : ' . implode(', ', $profile->exchanges));
            $this->line('Products  : ' . implode(', ', $profile->products));
        } catch (Throwable $e) {
            $this->warn('Profile fetch failed: ' . $e->getMessage());
        }

        $this->info('Connected ✓');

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
