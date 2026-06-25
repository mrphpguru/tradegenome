<?php

namespace App\Console\Commands;

use App\Domain\BrokerFeed\Services\FeedSessionWarmer;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * MSC-0 WS1 — warm every configured broker session before market open (and on demand at boot)
 * so the first 5-min capture tick has a live feed. Idempotent + retrying, which is what fixes
 * the cold-start "had to start capture twice" miss. Run it from the boot supervisor and the
 * scheduler; success = at least one configured provider is live.
 */
class EnsureFeedSessionsCommand extends Command
{
    protected $signature = 'feed:ensure
        {--user= : Owner user id (defaults to the first user)}
        {--attempts=3 : Connect attempts per provider}
        {--backoff=2000 : Milliseconds between attempts (lets the sidecar finish booting)}';

    protected $description = 'Bring configured broker feed sessions live before capture (MSC-0 WS1).';

    public function handle(FeedSessionWarmer $warmer): int
    {
        $userId = $this->option('user') !== null
            ? (int) $this->option('user')
            : User::query()->orderBy('id')->value('id');

        if ($userId === null) {
            $this->error('No user found. Pass --user=<id> or seed a user first.');

            return self::FAILURE;
        }

        $providers = (array) config('brokerfeed.providers', []);
        if ($providers === []) {
            $this->error('No providers configured (brokerfeed.providers is empty).');

            return self::FAILURE;
        }

        $results = $warmer->warm($providers, $userId, (int) $this->option('attempts'), (int) $this->option('backoff'));

        $anyConnected = false;
        foreach ($results as $r) {
            $anyConnected = $anyConnected || $r->connected();
            $this->line(sprintf(
                '  %-9s %-9s attempts=%d  %s',
                $r->provider, strtoupper($r->status), $r->attempts, $r->message,
            ));

            if ($r->status === 'failed') {
                Log::warning('feed.warm.failed', ['provider' => $r->provider, 'attempts' => $r->attempts, 'message' => $r->message]);
            }
        }

        if (! $anyConnected) {
            $this->error('No feed session could be established — capture will fail until a provider is live.');

            return self::FAILURE;
        }

        $this->info('Feed ready — at least one provider live.');

        return self::SUCCESS;
    }
}
