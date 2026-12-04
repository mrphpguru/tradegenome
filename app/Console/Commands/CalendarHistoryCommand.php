<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Identity\Models\ExchangeSegment;
use App\Domain\MarketData\Identity\Services\TradingCalendarBootstrapper;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * D-N1 (doc 103 N3, owner 4 Dec 2026): a segment's trading calendar over a past range from the evidence — the segment's
 * stored bars, the bhavcopy captures of its underlyings, and the catalog's curated special sessions (muhurat, special
 * Saturdays). Rows the calendar keeper already wrote are kept. Prints what it would / did write; --dry-run writes nothing.
 */
class CalendarHistoryCommand extends Command
{
    protected $signature = 'market:calendar-history
        {--segment=NSE_IDX : Exchange segment code}
        {--venue=nse : Catalog venue (config/sessions.json markets.<venue>)}
        {--from=2021-08-02 : First date (Y-m-d)}
        {--to= : Last date (default: yesterday)}
        {--dry-run : Report only}
        {--json : Print one JSON line (for the Feed Guard)}';

    protected $description = 'Backfill a segment\'s trading calendar from its bars, bhavcopy captures and catalog special sessions (D-N1).';

    public function handle(TradingCalendarBootstrapper $bootstrapper): int
    {
        $segment = ExchangeSegment::where('code', (string) $this->option('segment'))->first();
        if ($segment === null) {
            $this->error("unknown segment {$this->option('segment')}");

            return self::FAILURE;
        }
        $venue = (string) $this->option('venue');
        $from = CarbonImmutable::parse((string) $this->option('from'));
        $to = CarbonImmutable::parse((string) ($this->option('to') ?: CarbonImmutable::now('Asia/Kolkata')->subDay()->toDateString()));
        $underlyings = collect((array) config('marketdata.backfill.underlyings', []))
            ->filter(fn ($source) => $source === $venue)->keys()->all();

        $out = $bootstrapper->history($segment, $venue, $from, $to, $underlyings, (bool) $this->option('dry-run'));
        if ($this->option('json')) {
            $this->line((string) json_encode(['segment' => $segment->code] + $out, JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($out['written'] as $line) {
            $this->line('  '.$line);
        }
        $this->info(sprintf('%s %s → %s: %d written%s, %d kept, %d bhavcopy-only (data gap) days%s',
            $segment->code, $from->toDateString(), $to->toDateString(), count($out['written']),
            $this->option('dry-run') ? ' (dry run)' : '', $out['kept'], count($out['gaps']),
            $out['gaps'] ? ': '.implode(', ', $out['gaps']) : ''));
        if ($out['unknown']) {
            $this->warn('UNKNOWN sessions (bars on a weekend the catalog does not list; add them to config/sessions.json): '
                .implode(', ', $out['unknown']));
        }

        return self::SUCCESS;
    }
}
