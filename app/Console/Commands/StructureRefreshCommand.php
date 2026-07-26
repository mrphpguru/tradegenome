<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Detection\BarNormalizer;
use App\Domain\MarketData\Structure\Detection\DetectionOrchestrator;
use Illuminate\Console\Command;

/**
 * Keeps the Price Structure warehouse caught up with the candle feed: re-derives structure facts over
 * every configured (symbol, timeframe) so the market pages' swings / BOS / CHoCH / zones don't lag the
 * candles (the freshness gap that leaves the displayed structure stuck days behind price).
 *
 * FULL series per combo — deliberately, not a rolling window. FactId hashes the bar's ORDINAL index
 * within the loaded window, so only a stable window start yields stable ids. The full series is the
 * one window that is always stable, which makes every re-run idempotent (insert-or-ignore → no
 * duplicate facts). A sliding `--recent` window would re-index every bar and duplicate the whole store
 * on each pass, so it is intentionally NOT used here.
 *
 * Watch set + timeframes come from config('marketdata.structure'); symbols default to the capture
 * watch set (config('marketdata.capture.underlyings')) so this tracks the same instruments the feed
 * captures — add an instrument there and it is covered here for free. Scheduled hourly on trading days
 * (config-gated) in routes/console.php; also runnable by hand.
 */
final class StructureRefreshCommand extends Command
{
    protected $signature = 'structure:refresh
        {--symbols= : Comma-separated override (default: config watch set)}
        {--timeframes= : Comma-separated override (default: config timeframes)}';

    protected $description = 'Re-derive price-structure facts over the watch set × timeframes (full series, idempotent).';

    public function handle(BarNormalizer $normalizer, DetectionOrchestrator $orchestrator): int
    {
        $symbols = $this->resolveList($this->option('symbols'), $this->watchSet());
        $timeframes = $this->resolveList(
            $this->option('timeframes'),
            (array) config('marketdata.structure.timeframes', ['m15', 'h1', 'h4', 'd1'])
        );

        if ($symbols === [] || $timeframes === []) {
            $this->error('Nothing to refresh — empty symbols or timeframes.');

            return self::FAILURE;
        }

        $derived = 0;
        $skipped = 0;
        $newFacts = 0;
        $rows = [];

        foreach ($symbols as $symbol) {
            foreach ($timeframes as $tf) {
                $bars = $normalizer->load($symbol, $tf);   // full series → stable ordinal index → idempotent
                if ($bars === []) {
                    $skipped++;

                    continue;
                }

                $run = $orchestrator->run($symbol, $tf, $bars);
                $derived++;
                $newFacts += $run->fact_count;
                if ($run->fact_count > 0) {
                    $rows[] = [$symbol, $tf, number_format(count($bars)), $run->fact_count];
                }
            }
        }

        $this->info(sprintf(
            'structure:refresh — %d combos derived, %d skipped (no candles), %d new facts.',
            $derived, $skipped, $newFacts
        ));
        if ($rows !== []) {
            $this->table(['Symbol', 'TF', 'Bars', 'New facts'], $rows);
        }

        return self::SUCCESS;
    }

    /**
     * The instruments to derive: an explicit config list if set, otherwise the capture watch set so
     * structure coverage follows the feed automatically.
     *
     * @return list<string>
     */
    private function watchSet(): array
    {
        $configured = array_filter((array) config('marketdata.structure.symbols', []));
        if ($configured !== []) {
            return array_values(array_map(fn ($s) => strtoupper((string) $s), $configured));
        }

        return collect(config('marketdata.capture.underlyings', []))
            ->pluck('name')
            ->filter()
            ->map(fn ($n) => strtoupper((string) $n))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $default
     * @return list<string>
     */
    private function resolveList(?string $override, array $default): array
    {
        $source = ($override !== null && trim($override) !== '') ? explode(',', $override) : $default;

        return array_values(array_filter(array_map('trim', $source)));
    }
}
