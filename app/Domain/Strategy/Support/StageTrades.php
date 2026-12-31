<?php

namespace App\Domain\Strategy\Support;

use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;

/**
 * The trades of one rule version on paper or live, in the backtest's own row shape (TestRunTrades::shape), so every stage
 * is told with the same numbers (owner 31 Dec 2026: "click on paper it must display paper matrix and when live … live
 * matrix"). Read only. Paper = Sentinel's paper record. Live = only trades with real money: the leg trader's files
 * (auto/legs_run.py, one a trade) also hold its dry runs, which are left out.
 */
final class StageTrades
{
    public const PAPER = 'paper';

    public const LIVE = 'live';

    /** @return ?array{rows: list<array>, from_ms: int, to_ms: int, inr: bool, open: ?array, open_count: int} null = nothing was ever recorded there */
    public static function of(string $stage, StrategyVersion $version, string $market): ?array
    {
        return $stage === self::LIVE ? self::live($version, $market) : self::paper($version, $market);
    }

    private static function paper(StrategyVersion $version, string $market): ?array
    {
        $rec = PaperRecord::read($version->id, $market);
        if ($rec === null) {
            return null;
        }
        $inr = ($rec['unit'] ?? null) === 'inr';
        $raw = array_values(array_filter($rec['trades'] ?? [], fn ($t) => is_array($t) && isset($t['entry_ms']) && isset($t[$inr ? 'net_inr' : 'r'])));

        return self::pack($version, $market, $raw, $inr, strtotime((string) ($rec['since'] ?? '')) * 1000, strtotime((string) ($rec['updated_at'] ?? '')) * 1000)
            + ['open' => self::withStory(PaperRecord::open($rec), $version, $market), 'open_count' => count($rec['open'] ?? [])];
    }

    private static function withStory(?array $open, StrategyVersion $version, string $market): ?array
    {
        return $open === null ? null : $open + ['story' => $open['conf_ms'] === null ? null
            : route('system.builder-story', ['version' => $version->id, 'conf' => (int) $open['conf_ms'], 'market' => $market], false)];
    }

    /**
     * A version on paper beside its own backtest ($run: its finished official test on that market), the same numbers for both.
     *
     * @return array{run: StrategyTestRun, unit: string, paper: ?array, backtest: ?array, rows: list<array>, test_rows: list<array>, open: ?array, since: string, goal: int}
     */
    public static function compare(StrategyTestRun $run): array
    {
        $version = $run->version;
        $set = self::paper($version, (string) $run->market);
        $tested = TestRunTrades::tested($run);
        $testRows = TestRunTrades::rows($run);
        $back = BacktestNumbers::forRule($testRows, $tested, $version->ir, $run->market, isset($tested['money']));
        $paper = $set && $set['rows'] ? BacktestNumbers::forRule($set['rows'], $set, $version->ir, $run->market, $set['inr']) : null;

        return ['run' => $run, 'unit' => $paper['symbol'] ?? $back['symbol'] ?? '₹', 'paper' => $paper, 'backtest' => $back, 'rows' => $set['rows'] ?? [], 'test_rows' => $testRows,
            'open' => $set['open'] ?? null, 'since' => $set ? (string) BacktestNumbers::testDay($set['from_ms'], false, 'j M') : 'today', 'goal' => LiveGate::get()['min_paper_trades']];
    }

    private static function live(StrategyVersion $version, string $market): ?array
    {
        $all = [];
        foreach (glob(storage_path('bot-sentinel/legs/trades').'/*.json') ?: [] as $file) {
            $t = json_decode((string) file_get_contents($file), true);
            if (is_array($t) && ($t['real'] ?? false) === true && (int) ($t['version_id'] ?? 0) === $version->id && ($t['market'] ?? null) === $market) {
                $all[] = $t;
            }
        }
        $done = array_filter($all, fn ($t) => in_array($t['state'], ['closed', 'undone'], true) && isset($t['money']['net_inr']));
        $raw = array_values(array_map(fn ($t) => [
            'entry_ms' => (int) $t['opened_ms'], 'exit_ms' => $t['done_ms'] ?? null, 'side' => 'long', 'net_inr' => (float) $t['money']['net_inr'],
            'charges_inr' => $t['money']['charges_inr'] ?? null, 'position_exit' => $t['state'] === 'undone' ? 'taken_back' : 'closed',
            'legs' => array_values(array_filter(array_map(self::liveLeg(...), $t['legs'] ?? []))),
        ] + (preg_match('/\|(\d+)$/', (string) ($t['key'] ?? ''), $m) ? ['conf_ms' => (int) $m[1]] : []), $done));
        usort($raw, fn ($a, $b) => $a['entry_ms'] <=> $b['entry_ms']);
        if ($all === []) {
            return null;
        }

        return self::pack($version, $market, $raw, true, (int) min(array_column($all, 'opened_ms')), (int) max(array_map(fn ($t) => $t['done_ms'] ?? $t['looked_ms'] ?? $t['opened_ms'], $all)))
            + ['open' => null, 'open_count' => count($all) - count($done)];
    }

    /** One leg as LegWords reads it: what was really filled, bought and sold; null when nothing was. */
    private static function liveLeg(array $lg): ?array
    {
        $avg = function (bool $entry) use ($lg): ?float {
            $rows = array_filter($lg['orders'] ?? [], fn ($o) => ($o['filled'] ?? 0) > 0 && ($o['side'] === $lg['side']) === $entry);
            $n = array_sum(array_column($rows, 'filled'));

            return $n > 0 ? array_sum(array_map(fn ($o) => $o['avg'] * $o['filled'], $rows)) / $n : null;
        };

        return ($in = $avg(true)) === null ? null : ['side' => $lg['side'], 'kind' => $lg['kind'], 'strike' => $lg['strike'] ?? null, 'expiry' => $lg['expiry'] ?? null,
            'lots' => $lg['lots'] ?? null, 'qty' => $lg['qty'] ?? null, 'entry' => $in, 'exit' => $avg(false)];
    }

    private static function pack(StrategyVersion $version, string $market, array $raw, bool $inr, int $from, int $to): array
    {
        $rows = TestRunTrades::shape($raw, $version, $market);
        $first = $rows[0]['ms'] ?? $from;

        return ['rows' => $rows, 'inr' => $inr, 'from_ms' => $from > 0 ? min($from, $first) : $first, 'to_ms' => max($to, $first)];
    }
}
