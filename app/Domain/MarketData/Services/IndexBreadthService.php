<?php

namespace App\Domain\MarketData\Services;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\Breadth;
use App\Domain\MarketData\Models\InstrumentMaster;

/**
 * Advance/decline breadth for an index basket. Constituent membership isn't in any
 * broker scrip master, so it's read from a versioned repo file (refreshed on NSE
 * rebalance). Resolves each name to its Kotak cash equity (<name>-EQ on nse_cm),
 * batch-quotes them, and counts up/down/flat. Honest about coverage: `quoted` may
 * be below `total` when a name isn't in the imported master.
 */
final class IndexBreadthService
{
    /** @var array<string, array<int, string>>|null */
    private ?array $constituents = null;

    public function __construct(private readonly MarketQuoteProvider $quotes) {}

    public function breadthFor(string $indexKey): Breadth
    {
        $names = $this->constituents()[$indexKey] ?? [];
        if ($names === []) {
            return Breadth::empty();
        }

        $symbols = array_map(fn ($n) => $n.'-EQ', $names);
        $rows = InstrumentMaster::query()
            ->where('source', 'kotak')
            ->where('exchange', 'nse_cm')
            ->whereIn('symbol', $symbols)
            ->get();

        $quoteMap = $this->quotes->quotesFor($rows);

        $advances = $declines = $unchanged = $quoted = 0;
        foreach ($rows as $row) {
            $quote = $quoteMap[$row->id] ?? null;
            if ($quote === null) {
                continue;
            }
            $quoted++;
            match (true) {
                $quote->change > 0 => $advances++,
                $quote->change < 0 => $declines++,
                default            => $unchanged++,
            };
        }

        return new Breadth($advances, $declines, $unchanged, $quoted, count($names));
    }

    /** @return array<string, array<int, string>> */
    private function constituents(): array
    {
        if ($this->constituents === null) {
            $json = json_decode((string) file_get_contents(
                app_path('Domain/MarketData/Data/index_constituents.json')
            ), true);

            // Drop the leading `_meta` block; keep only index → [names].
            $this->constituents = collect($json)
                ->reject(fn ($v, $k) => $k === '_meta')
                ->map(fn ($v) => (array) $v)
                ->all();
        }

        return $this->constituents;
    }
}
