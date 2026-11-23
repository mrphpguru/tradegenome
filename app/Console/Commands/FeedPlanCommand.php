<?php

namespace App\Console\Commands;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Services\MarketSession;
use Illuminate\Console\Command;

/**
 * What the option-chain capture is expected to deliver, as JSON for the Feed Guard (docs/api-work/17 Z0 / Z1): every
 * active policy underlying whose run is scheduled (marketdata.capture.session_providers), the run's broker, the
 * expiries it expects each minute, and each run's hours. Read-only; the same catalog and sessions the capture uses.
 */
class FeedPlanCommand extends Command
{
    protected $signature = 'market:feed-plan';

    protected $description = 'Print the expected option-chain capture (items, runs, hours) as JSON for the Feed Guard';

    public function handle(ActiveCollectionCatalog $catalog, MarketSession $session): int
    {
        $providers = (array) config('marketdata.capture.session_providers', []);
        $runs = [];
        foreach ($providers as $run => $provider) {
            $hours = $session->hours((string) $run);
            if ($hours !== null) {
                $runs[$run] = ['provider' => (string) $provider] + $hours;
            }
        }
        $items = [];
        foreach ($catalog->optionChainSpecs() as $spec) {
            $run = (string) ($spec['session'] ?? '');
            if (! isset($runs[$run])) {
                continue;  // a run that is not scheduled is not collected (switched-off policies)
            }
            $items[] = ['name' => (string) $spec['name'], 'run' => $run, 'segment' => (string) ($spec['opt'] ?? ''),
                'expiry_count' => max(1, (int) ($spec['expiry_count'] ?? 1))];
        }
        $this->line((string) json_encode(['generated_at' => now('UTC')->toIso8601String(),
            'enabled' => (bool) config('marketdata.capture.enabled'), 'runs' => $runs, 'items' => $items],
            JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
