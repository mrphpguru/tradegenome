<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Dataset\DaySettler;
use App\Domain\MarketData\Dataset\FeedReconciler;
use App\Domain\MarketData\Dataset\SourceEquivalence;
use App\Domain\MarketData\Dataset\SpareTrimmer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Doc 18 · three sources, one truth — the nightly dataset work, run by the Feed Guard by itself (owner 27 Nov 2026):
 *   settle     each broker's own final 1-minute bars for the day → instrument_bars_raw, then promote
 *   promote    live minutes taken from a fallback broker → the primary's settled copy (doc 18 D1, owner 4 Dec 2026)
 *   reconcile  completeness + identical-value counts per broker, per series → feed_reconciliation
 *   trim       spare copies older than the retention, where the primary has the same minute (--dry counts only)
 *   status     one JSON summary: the day's coverage, what is short, which brokers are proven equivalent
 * Every action prints one JSON line (the Feed Guard reads it). --date = the IST trading day (default yesterday).
 */
class MarketDatasetCommand extends Command
{
    protected $signature = 'market:dataset {action : settle|promote|reconcile|trim|status} {--date= : IST trading day, default yesterday} {--dry : trim: count only}';

    protected $description = 'Doc 18 dataset keeping: settle bars per broker, reconcile brokers, trim spare copies, status.';

    public function handle(DaySettler $settler, FeedReconciler $reconciler, SpareTrimmer $trimmer, SourceEquivalence $equivalence): int
    {
        $day = $this->option('date')
            ? CarbonImmutable::parse((string) $this->option('date').' 12:00', 'Asia/Kolkata')
            : CarbonImmutable::now('Asia/Kolkata')->subDay()->setTime(12, 0);
        $out = match ((string) $this->argument('action')) {
            'settle' => ['settled' => $settler->settle($day), 'promoted' => $settler->promote($day)],
            'promote' => ['promoted' => $settler->promote($day)],
            'reconcile' => ['rows' => count($reconciler->reconcile($day))],
            'trim' => ['trimmed' => $trimmer->trim(dry: (bool) $this->option('dry'))],
            'status' => $this->status($day->toDateString(), $equivalence),
            default => null,
        };
        if ($out === null) {
            $this->error('action must be settle|promote|reconcile|trim|status');

            return self::INVALID;
        }
        $this->line((string) json_encode(['date' => $day->toDateString()] + $out, JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /** @return array<string, mixed> */
    private function status(string $date, SourceEquivalence $equivalence): array
    {
        $rows = DB::table('feed_reconciliation')->where('trade_date', $date)->get();
        $short = [];
        $totals = [];
        foreach ($rows->groupBy(fn ($r) => $r->data_type.'|'.$r->scope) as $series) {
            $p = $series->first(fn ($r) => $r->provider === $r->primary_provider);
            $type = (string) $series->first()->data_type;
            if ($type === 'chains_eod') {
                continue;
            }
            $expected = (int) $series->max('expected');
            $have = (int) ($p->have ?? 0);
            $totals[$type]['expected'] = ($totals[$type]['expected'] ?? 0) + $expected;
            $totals[$type]['primary'] = ($totals[$type]['primary'] ?? 0) + min($have, $expected);
            if ($have < $expected) {
                $short[] = ['type' => $type, 'scope' => $series->first()->scope, 'primary' => $series->first()->primary_provider,
                    'have' => $have, 'expected' => $expected,
                    'others' => $series->filter(fn ($r) => $r->provider !== $r->primary_provider)->mapWithKeys(fn ($r) => [$r->provider => (int) $r->have])->all()];
            }
        }
        $proven = [];
        foreach ($rows->filter(fn ($r) => $r->provider !== $r->primary_provider && $r->data_type !== 'chains_eod')
            ->unique(fn ($r) => $r->data_type.'|'.$r->market.'|'.$r->provider) as $r) {
            $proven[] = ['type' => $r->data_type, 'market' => $r->market, 'provider' => $r->provider]
                + $equivalence->status((string) $r->data_type, (string) $r->market, (string) $r->provider);
        }

        return ['series' => $rows->count(), 'totals' => $totals, 'short' => $short, 'equivalence' => $proven];
    }
}
