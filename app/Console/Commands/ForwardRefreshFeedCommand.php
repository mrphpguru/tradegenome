<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Readers\CanonicalSeriesResolver;
use App\Domain\MarketData\ControlCenter\ActiveCollectionCatalog;
use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps deployed forward tests fed (FT-1's hard dependency): checks that every instrument under an active forward
 * test is collected by the canonical bar sync, then advances every active test over the data that sync stored.
 *
 * Forward tests read the canonical store (`instrument_bars`), which the scheduled canonical sync keeps current under
 * the instrument's collection policy. Until 21 Nov 2026 this command downloaded candles itself through
 * dataset:ingest-candles, a writer of the retired `market_candles` store that LegacyCandleWriteGuard blocks, so the
 * refresh failed silently after the August cutover (docs/TODO.md G12). It never creates a collection policy: what
 * the platform collects is the owner's decision, so an uncollected instrument is reported, not added.
 */
class ForwardRefreshFeedCommand extends Command
{
    protected $signature = 'forward:refresh-feed';

    protected $description = 'Check each active forward test\'s instrument is collected (canonical bars), then advance the tests (FT-1).';

    public function handle(CanonicalSeriesResolver $resolver, ActiveCollectionCatalog $collection): int
    {
        $targets = $this->targets();
        if ($targets->isEmpty()) {
            $this->warn('No active forward tests — nothing to refresh.');

            return self::SUCCESS;
        }

        $collected = 0;
        foreach ($targets as $t) {
            if ($this->isCollected($t['instrument'], $resolver, $collection)) {
                $collected++;
                $this->line("✓ {$t['instrument']} {$t['granularity']} collected by the canonical bar sync");
            } else {
                $this->warn("✗ {$t['instrument']} {$t['granularity']} has no live bars collection policy — its forward tests "
                    .'see no new bars until one is added (Market data → Onboard); history: php artisan market:backfill-history '
                    ."--instrument={$t['instrument']}");
            }
        }

        $this->call('forward:advance', ['--all' => true]);

        $this->info("Feed check complete — {$collected}/{$targets->count()} instruments collected, active tests advanced.");

        return self::SUCCESS;
    }

    /**
     * Distinct (instrument, granularity) under active forward tests. Public + side-effect-free for testing.
     *
     * @return Collection<int, array{instrument:string,granularity:string}>
     */
    public function targets(): Collection
    {
        return ForwardTest::query()
            ->where('status', ForwardTestStatus::Active)
            ->get(['instrument', 'granularity'])
            ->map(fn (ForwardTest $t) => [
                'instrument' => strtoupper((string) $t->instrument),
                'granularity' => (string) $t->granularity,
            ])
            ->unique(fn ($t) => $t['instrument'].'|'.$t['granularity'])
            ->values();
    }

    /** The instruments the CandleReader reads for this symbol (index / spot, else its futures): any one collected. */
    private function isCollected(string $symbol, CanonicalSeriesResolver $resolver, ActiveCollectionCatalog $collection): bool
    {
        $spot = $resolver->spotOrIndex($symbol);
        $ids = $spot !== null ? [$spot] : array_column($resolver->frontMonthChain($symbol), 'id');
        foreach ($ids as $id) {
            $product = DB::table('instruments')->where('id', $id)->value('product_id');
            if ($collection->instrumentHasLiveBars($id, $product !== null ? (int) $product : null)) {
                return true;
            }
        }

        return false;
    }
}
