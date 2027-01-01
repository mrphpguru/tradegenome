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
 * Exam-day isolation on the pages (split-guard-1, owner 1 Jan 2027: "Ensure the raw dataset is strictly isolated with no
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

    /** Has this strategy's exam on today's exam days been scored (a finished search's exam, or paper trading)? */
    public static function consumed(?StrategyVersion $version): bool
    {
        if ($version === null) {
            return true;
        }
        $sid = (int) $version->strategy_id;
        $memo = app('request')->attributes;  // once per request (a page asks for many runs of one strategy), never across requests
        $key = 'exam-window-consumed:'.$sid;
        if (! $memo->has($key)) {
            $w = self::window();
            $ids = StrategyVersion::where('strategy_id', $sid)->pluck('id');
            $memo->set($key, StrategySearch::whereIn('strategy_version_id', $ids)->where('status', SearchStatus::Done)
                ->whereNotNull('exam_from')->where('exam_to', '>=', $w['from'])->get()->contains(fn ($s) => isset($s->result['exam']['base']))
                || StrategyStageChange::whereIn('strategy_version_id', $ids)->where('stage', StrategyStage::Paper)->exists());
        }

        return (bool) $memo->get($key);
    }

    /** Should this run's exam-day trades be hidden now? Exam runs and the scoring pipeline see them. */
    public static function hides(StrategyTestRun $run): bool
    {
        if (self::$scoring > 0 || $run->kind === StrategyTestRun::EXAM) {
            return false;
        }
        // never load the run's relation here: callers tell a fully read run from a light one by what it has loaded
        return ! self::consumed($run->relationLoaded('version') ? $run->version : StrategyVersion::find($run->strategy_version_id));
    }

    /** The trades (stored rows with entry_ms) an analysis may see: before today's exam days. */
    public static function mask(array $trades): array
    {
        $to = self::window()['from_ms'];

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
            if (str_starts_with((string) $k, 'exam-window-consumed:')) {
                app('request')->attributes->remove($k);
            }
        }
    }
}
