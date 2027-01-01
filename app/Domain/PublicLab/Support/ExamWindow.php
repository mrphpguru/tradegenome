<?php

namespace App\Domain\PublicLab\Support;

use App\Domain\Strategy\Enums\SearchStatus;
use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategySearch;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\StrategyCompiler\Blocks\SearchSpace;
use Carbon\CarbonImmutable;

/**
 * Exam-day isolation on the pages (split-guard-1, split-rule-1: the owner's standing rule of 1 Jan 2027 "strictly partition the
 * historical data into In-Sample and Out-of-Sample … used strictly for one final evaluation without allowing rule modifications
 * based on its results"; split-guard-1, owner 1 Jan 2027: "Ensure the raw dataset is strictly isolated with no
 * lookahead bias, keeping training and unseen exam periods completely separate"). Today's exam days are the search's sealed
 * days (the config's sealed_days before yesterday, as SearchDesk and Sentinel's bench.windows). A backtest's trades on those
 * days are hidden from every page until the strategy's exam has been scored: a finished search of any of its versions sat an
 * exam on them, or one of its versions went on paper. Only the scoring pipeline reads them before that (scoring()), and
 * every such read is a line of the audit log Sentinel's exam_guard writes too.
 */
final class ExamWindow
{
    private static int $scoring = 0;

    /** @return array{from: string, to: string, from_ms: int, to_ms: int} today's exam days (to = the cut, not included) */
    public static function window(?CarbonImmutable $now = null): array
    {
        $cut = ($now ?? CarbonImmutable::now('Asia/Kolkata'))->setTimezone('Asia/Kolkata')->subDay()->startOfDay();
        $from = $cut->subDays((int) SearchSpace::config()['sealed_days']);

        return ['from' => $from->toDateString(), 'to' => $cut->subDay()->toDateString(), 'from_ms' => $from->getTimestampMs(), 'to_ms' => $cut->getTimestampMs()];
    }

    /**
     * The strategy's newest exam use: a finished search's exam (its days), or paper (every day up to its start, since paper
     * trades on from there). null = its exam was never used. Versions made after it have no clean exam on those days
     * (the owner's rule, 1 Jan 2027: no rule changes from the out-of-sample result).
     *
     * @return ?array{from: string, to: string, at: CarbonImmutable, how: string}
     */
    public static function used(?StrategyVersion $version): ?array
    {
        if ($version === null) {
            return null;
        }
        $sid = (int) $version->strategy_id;
        $memo = app('request')->attributes;  // once per request (a page asks for many runs of one strategy), never across requests
        $key = 'exam-window-used:'.$sid;
        if (! $memo->has($key)) {
            $ids = StrategyVersion::where('strategy_id', $sid)->pluck('id');
            $s = StrategySearch::whereIn('strategy_version_id', $ids)->where('status', SearchStatus::Done)->whereNotNull('exam_from')
                ->orderByDesc('exam_to')->get()->first(fn ($s) => isset($s->result['exam']['base']));
            $paper = StrategyStageChange::whereIn('strategy_version_id', $ids)->where('stage', StrategyStage::Paper)->oldest('id')->first();
            $memo->set($key, $paper ? ['from' => '', 'to' => '', 'at' => CarbonImmutable::parse($paper->created_at), 'how' => 'paper']
                : ($s ? ['from' => $s->exam_from->toDateString(), 'to' => $s->exam_to->toDateString(), 'at' => CarbonImmutable::parse($s->finished_at), 'how' => 'search '.$s->id] : null));
        }

        return $memo->get($key);
    }

    /** Was this version made after its strategy's exam was used (so its numbers on those days are not out-of-sample)? */
    public static function madeAfter(StrategyVersion $version): ?array
    {
        $u = self::used($version);

        return $u !== null && $u['how'] !== 'paper' && $version->created_at !== null && CarbonImmutable::parse($version->created_at)->gt($u['at']) ? $u : null;
    }

    /**
     * The days of this run a page must not see now: today's exam days, less the days an exam of its strategy already used
     * (those count as learning days from then on; the days after them stay sealed). null = nothing hidden: an exam run, the
     * scoring pipeline, a strategy on paper, or every exam day already used.
     *
     * @return ?array{from: string, to: string, from_ms: int, to_ms: int}
     */
    public static function hidden(StrategyTestRun $run): ?array
    {
        if (self::$scoring > 0 || $run->kind === StrategyTestRun::EXAM) {
            return null;
        }
        $w = self::window();
        // never load the run's relation here: callers tell a fully read run from a light one by what it has loaded
        $u = self::used($run->relationLoaded('version') ? $run->version : StrategyVersion::find($run->strategy_version_id));
        if ($u !== null && $u['how'] === 'paper') {
            return null;  // paper trades on from its start: every day is scored
        }
        if ($u !== null && $u['to'] >= $w['from']) {
            $from = CarbonImmutable::parse($u['to'], 'Asia/Kolkata')->addDay();
            if ($from->toDateString() > $w['to']) {
                return null;
            }
            $w = ['from' => $from->toDateString(), 'from_ms' => $from->getTimestampMs()] + $w;
        }

        return $w;
    }

    /** Should this run's exam-day trades be hidden now? */
    public static function hides(StrategyTestRun $run): bool
    {
        return self::hidden($run) !== null;
    }

    /** The trades (stored rows with entry_ms) an analysis may see: before the hidden days (default: today's exam days). */
    public static function mask(array $trades, ?array $span = null): array
    {
        $to = ($span ?? self::window())['from_ms'];

        return array_values(array_filter($trades, fn ($t) => (int) ($t['entry_ms'] ?? $t['ms'] ?? 0) < $to));
    }

    /**
     * Run $read as the scoring pipeline (the search's one-time exam, its plan): exam days unmasked, the read logged.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function scoring(string $who, callable $read): mixed
    {
        $w = self::window();
        self::audit($who, 'scored', $w['from'], $w['to']);
        self::$scoring++;
        try {
            return $read();
        } finally {
            self::$scoring--;
        }
    }

    /** One line of the shared audit log (storage/bot-sentinel/logs/exam-access.jsonl). */
    public static function audit(string $who, string $action, string $from, string $to, array $more = []): void
    {
        $path = storage_path('bot-sentinel/logs/exam-access.jsonl');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, json_encode(['at' => now('Asia/Kolkata')->toIso8601String(), 'side' => 'laravel', 'who' => $who, 'action' => $action,
            'from' => $from, 'to' => $to, ...$more], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
    }

    /** Tests: forget what this request worked out. */
    public static function forget(): void
    {
        foreach (array_keys(app('request')->attributes->all()) as $k) {
            if (str_starts_with((string) $k, 'exam-window-used:')) {
                app('request')->attributes->remove($k);
            }
        }
    }
}
