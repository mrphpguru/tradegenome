<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Repositories\Contracts\BrokerSessionRepository;
use App\Domain\BrokerFeed\Services\BrokerFeedManager;
use App\Models\User;
use Illuminate\Console\Command;

class BrokerStatusCommand extends Command
{
    protected $signature = 'broker:status {--user= : Operating user id (defaults to the first user)}';

    protected $description = 'Show the current broker session freshness without re-authenticating.';

    public function handle(BrokerFeedManager $manager, BrokerSessionRepository $sessions): int
    {
        $user = $this->resolveUser();

        if ($user === null) {
            $this->error('No user found. Pass --user=<id> or seed a user first.');

            return self::FAILURE;
        }

        $session = $sessions->current($user->id, $manager->provider());

        if ($session === null) {
            $this->warn("No session for {$manager->provider()->label()} (user #{$user->id}).");

            return self::SUCCESS;
        }

        $this->table(
            ['provider', 'status', 'issued_at', 'fresh', 'last_error'],
            [[
                $session->provider->value,
                $session->status->value,
                (string) ($session->issued_at ?? '-'),
                $session->isFresh() ? 'yes' : 'no',
                $session->last_error ?? '-',
            ]],
        );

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
