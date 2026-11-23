<?php

namespace App\Console\Commands;

use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\MarketData\Provider\Limits\LimitDimension;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Limits\ProviderUsage;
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

    /** The sources whose requests ProviderUsage counts (doc 17 Z2). */
    private const COUNTED = ['smartapi', 'kotak', 'fyers'];

    public function handle(ActiveCollectionCatalog $catalog, MarketSession $session, ProviderLimitRegistry $registry): int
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
        $limits = [];
        foreach (self::COUNTED as $provider) {
            $declared = $registry->for($provider);
            foreach (['per_minute' => LimitDimension::RequestsPerMinute, 'per_day' => LimitDimension::RequestsPerDay] as $k => $dim) {
                $v = $declared->limit($dim);
                if ($v->isKnown()) {
                    $limits[$provider][$k] = ['value' => $v->value, 'source' => $v->source->value, 'note' => $v->note];
                }
            }
        }
        $this->line((string) json_encode(['generated_at' => now('UTC')->toIso8601String(),
            'enabled' => (bool) config('marketdata.capture.enabled'), 'runs' => $runs, 'items' => $items,
            // the counter keys as stored: Laravel puts its Redis prefix in front of every key
            'usage' => ['prefix' => config('database.redis.options.prefix', '').ProviderUsage::PREFIX,
                'providers' => self::COUNTED, 'limits' => $limits]],
            JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
